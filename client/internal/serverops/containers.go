package serverops

import (
	"encoding/json"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
)

// Container (runtime.containers), nur aus Dateien:
//   - Docker: /var/lib/docker/containers/<id>/config.v2.json (Name, Abbild, Zustand, Zeiten, Neustarts, von den Labels nur
//     com.docker.compose.project/service, veröffentlichte Ports ohne Host-IP; ersatzweise die Port-Freigaben aus
//     hostconfig.json). Umgebung, Befehl, Mounts und übrige Labels werden beim Dekodieren verworfen bzw. nicht gemeldet.
//   - Podman (rootful): /var/lib/containers/storage/overlay-containers/containers.json (Name, Abbild); läuft = ein
//     Prozess steckt in der cgroup libpod-<id>.scope.
//   - LXC: /var/lib/lxc/<Name>/config (Name, Distribution aus lxc.include); läuft = ein Prozess in der cgroup
//     lxc.payload.<Name> bzw. lxc/<Name>.
const maxContainerPorts = 20

var (
	composeRe = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$`)
	lxcDistRe = regexp.MustCompile(`(?m)^\s*lxc\.include\s*=\s*\S*/config/([a-z0-9]+)\.common\.conf\s*$`)
)

// dockerConfig: die übernommenen Felder aus config.v2.json.
type dockerConfig struct {
	Name   string `json:"Name"`
	Config struct {
		Image  string            `json:"Image"`
		Labels map[string]string `json:"Labels"`
	} `json:"Config"`
	State struct {
		Running    bool   `json:"Running"`
		Paused     bool   `json:"Paused"`
		Restarting bool   `json:"Restarting"`
		Dead       bool   `json:"Dead"`
		ExitCode   int    `json:"ExitCode"`
		StartedAt  string `json:"StartedAt"`
		FinishedAt string `json:"FinishedAt"`
		Health     *struct {
			Status string `json:"Status"`
		} `json:"Health"`
	} `json:"State"`
	RestartCount    int `json:"RestartCount"`
	NetworkSettings struct {
		Ports map[string][]struct {
			HostPort string `json:"HostPort"`
		} `json:"Ports"`
	} `json:"NetworkSettings"`
}

// cgroupContainers: IDs (Docker/Podman/containerd) und LXC-Namen, in deren cgroup gerade ein Prozess läuft.
func cgroupContainers(proc string) (ids, lxc map[string]bool) {
	ids, lxc = map[string]bool{}, map[string]bool{}
	entries, err := os.ReadDir(proc)
	if err != nil {
		return ids, lxc
	}
	n := 0
	for _, e := range entries {
		if _, err := strconv.Atoi(e.Name()); err != nil {
			continue
		}
		if n++; n > procMaxPIDs {
			break
		}
		path := cgroupPath(readSmall(proc+"/"+e.Name()+"/cgroup", 8192))
		kind, name, id := cgroupGroup(path)
		if kind != KindContainer {
			continue
		}
		if id != "" {
			ids[id] = true
		} else if name != "" {
			lxc[name] = true
		}
	}
	return ids, lxc
}

// readContainers liest die Container aller Engines (laufende zuerst, dann nach Engine und Name).
func (c *Collector) readContainers() ([]api.ContainerInfo, bool) {
	root := c.Root
	running, lxcRunning := cgroupContainers(root + "/proc")
	var out []api.ContainerInfo
	truncated := false
	files, _ := filepath.Glob(root + "/var/lib/docker/containers/*/config.v2.json")
	sort.Strings(files)
	for _, f := range files {
		if len(out) >= 2*maxContainers {
			truncated = true
			break
		}
		b := readSmall(f, 4<<20)
		var cfg dockerConfig
		if b == "" || json.Unmarshal([]byte(b), &cfg) != nil {
			continue
		}
		ci := containerInfo(cfg, filepath.Base(filepath.Dir(f)))
		if len(ci.Ports) == 0 {
			ci.Ports = hostConfigPorts(filepath.Join(filepath.Dir(f), "hostconfig.json"))
		}
		out = append(out, ci)
	}
	out = append(out, podmanContainers(root, running)...)
	out = append(out, lxcContainers(root, lxcRunning)...)
	sort.SliceStable(out, func(i, j int) bool {
		ri, rj := out[i].State == "running", out[j].State == "running"
		if ri != rj {
			return ri
		}
		if out[i].Engine != out[j].Engine {
			return out[i].Engine < out[j].Engine
		}
		return out[i].Name < out[j].Name
	})
	if len(out) > maxContainers {
		out, truncated = out[:maxContainers], true
	}
	return out, truncated
}

func containerInfo(cfg dockerConfig, id string) api.ContainerInfo {
	name := strings.TrimPrefix(cfg.Name, "/")
	if !safeNameRe.MatchString(name) {
		name = ""
		if len(id) >= 12 && isHex(id) {
			name = id[:12]
		}
	}
	ci := api.ContainerInfo{Engine: "docker", Name: name, RestartCount: max(0, cfg.RestartCount), Ports: []api.ContainerPort{}}
	if imageRe.MatchString(cfg.Config.Image) {
		ci.Image = cfg.Config.Image
	}
	if p := cfg.Config.Labels["com.docker.compose.project"]; composeRe.MatchString(p) {
		ci.ComposeProject = p
		if s := cfg.Config.Labels["com.docker.compose.service"]; composeRe.MatchString(s) {
			ci.ComposeService = s
		}
	}
	st := cfg.State
	started, finished := dockerTime(st.StartedAt), dockerTime(st.FinishedAt)
	switch {
	case st.Dead:
		ci.State = "dead"
	case st.Paused:
		ci.State = "paused"
	case st.Restarting:
		ci.State = "restarting"
	case st.Running:
		ci.State = "running"
	case started == nil:
		ci.State = "created"
	default:
		ci.State = "exited"
	}
	ci.StartedAt = started
	if ci.State != "running" && ci.State != "paused" {
		ci.FinishedAt = finished
		if ci.State == "exited" || ci.State == "dead" {
			code := st.ExitCode
			ci.ExitCode = &code
		}
	}
	if st.Health != nil && subStateRe.MatchString(st.Health.Status) {
		ci.Health = st.Health.Status
	}
	for spec, binds := range cfg.NetworkSettings.Ports {
		for _, b := range binds {
			ci.Ports = addPort(ci.Ports, spec, b.HostPort)
		}
	}
	sortContainerPorts(ci.Ports)
	return ci
}

// hostConfigPorts: konfigurierte Port-Freigaben (HostConfig.PortBindings) eines nicht laufenden Containers.
func hostConfigPorts(path string) []api.ContainerPort {
	var hc struct {
		PortBindings map[string][]struct {
			HostPort string `json:"HostPort"`
		} `json:"PortBindings"`
	}
	ports := []api.ContainerPort{}
	if json.Unmarshal([]byte(readSmall(path, 1<<20)), &hc) != nil {
		return ports
	}
	for spec, binds := range hc.PortBindings {
		for _, b := range binds {
			ports = addPort(ports, spec, b.HostPort)
		}
	}
	sortContainerPorts(ports)
	return ports
}

// addPort: „80/tcp“ mit Host-Port (leer = nicht veröffentlicht); gleiche Freigaben (IPv4/IPv6) nur einmal.
func addPort(list []api.ContainerPort, spec, hostPort string) []api.ContainerPort {
	cp, proto, _ := strings.Cut(spec, "/")
	c, err1 := strconv.Atoi(cp)
	h, err2 := strconv.Atoi(hostPort)
	if err1 != nil || err2 != nil || c < 1 || c > 65535 || h < 1 || h > 65535 || len(list) >= maxContainerPorts {
		return list
	}
	if proto != "udp" && proto != "sctp" {
		proto = "tcp"
	}
	p := api.ContainerPort{ContainerPort: c, HostPort: h, Proto: proto}
	for _, x := range list {
		if x == p {
			return list
		}
	}
	return append(list, p)
}

func sortContainerPorts(list []api.ContainerPort) {
	sort.Slice(list, func(i, j int) bool {
		if list[i].HostPort != list[j].HostPort {
			return list[i].HostPort < list[j].HostPort
		}
		return list[i].Proto < list[j].Proto
	})
}

// podmanContainers: rootful Podman (containers.json des Speichers; Zustand aus den cgroups).
func podmanContainers(root string, running map[string]bool) []api.ContainerInfo {
	var list []struct {
		ID       string   `json:"id"`
		Names    []string `json:"names"`
		Metadata string   `json:"metadata"`
	}
	b := readSmall(root+"/var/lib/containers/storage/overlay-containers/containers.json", 16<<20)
	if b == "" || json.Unmarshal([]byte(b), &list) != nil {
		return nil
	}
	var out []api.ContainerInfo
	for _, c := range list {
		if len(out) >= maxContainers || len(c.ID) != 64 || !isHex(c.ID) {
			continue
		}
		var meta struct {
			ImageName string `json:"image-name"`
			Name      string `json:"name"`
		}
		_ = json.Unmarshal([]byte(c.Metadata), &meta)
		name := meta.Name
		if name == "" && len(c.Names) > 0 {
			name = c.Names[0]
		}
		if !safeNameRe.MatchString(name) {
			name = c.ID[:12]
		}
		ci := api.ContainerInfo{Engine: "podman", Name: name, State: "stopped", Ports: []api.ContainerPort{}}
		if imageRe.MatchString(meta.ImageName) {
			ci.Image = meta.ImageName
		}
		if running[c.ID] {
			ci.State = "running"
		}
		out = append(out, ci)
	}
	return out
}

// lxcContainers: /var/lib/lxc/<Name>/config (Zustand aus den cgroups, Abbild = Distribution aus lxc.include).
func lxcContainers(root string, running map[string]bool) []api.ContainerInfo {
	files, _ := filepath.Glob(root + "/var/lib/lxc/*/config")
	sort.Strings(files)
	var out []api.ContainerInfo
	for _, f := range files {
		name := filepath.Base(filepath.Dir(f))
		if len(out) >= maxContainers || !safeNameRe.MatchString(name) {
			continue
		}
		ci := api.ContainerInfo{Engine: "lxc", Name: name, State: "stopped", Ports: []api.ContainerPort{}}
		if m := lxcDistRe.FindStringSubmatch(readSmall(f, 256<<10)); m != nil {
			ci.Image = m[1]
		}
		if running[name] {
			ci.State = "running"
		}
		out = append(out, ci)
	}
	return out
}

// dockerTime: RFC 3339 (mit Nanosekunden); „0001-01-01T00:00:00Z“ = nie.
func dockerTime(v string) *time.Time {
	t, err := time.Parse(time.RFC3339Nano, v)
	if err != nil || t.Year() < 2000 {
		return nil
	}
	t = t.UTC().Truncate(time.Second)
	return &t
}
