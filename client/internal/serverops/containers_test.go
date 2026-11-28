package serverops

import (
	"encoding/json"
	"strings"
	"testing"
	"time"
)

func TestContainersDockerPodmanLXC(t *testing.T) {
	root := t.TempDir()
	web := strings.Repeat("a1", 32)
	db := strings.Repeat("b2", 32)
	pod := strings.Repeat("c3", 32)
	podStopped := strings.Repeat("d4", 32)
	// Docker: Compose-Projekt, veröffentlichte Ports (IPv4 und IPv6 = einmal), Labels/Umgebung bleiben drin
	write(t, root+"/var/lib/docker/containers/"+web+"/config.v2.json", `{"Name":"/shop-web-1","RestartCount":0,
		"Config":{"Image":"nginx:1.27","Env":["DB_PASSWORD=geheim"],"Labels":{"com.docker.compose.project":"shop","com.docker.compose.service":"web","traefik.http.routers.x.rule":"Host(`+"`intern.example`"+`)","secret":"geheim"}},
		"State":{"Running":true,"StartedAt":"2026-11-08T09:00:00Z","FinishedAt":"0001-01-01T00:00:00Z"},
		"NetworkSettings":{"Ports":{"80/tcp":[{"HostIp":"203.0.113.7","HostPort":"8080"},{"HostIp":"::","HostPort":"8080"}],"443/tcp":null,"53/udp":[{"HostIp":"0.0.0.0","HostPort":"5353"}]}}}`)
	// gestoppt: Ports aus hostconfig.json
	write(t, root+"/var/lib/docker/containers/"+db+"/config.v2.json", `{"Name":"/shop-db-1","Config":{"Image":"mariadb:11.4","Labels":{"com.docker.compose.project":"shop","com.docker.compose.service":"db"}},
		"State":{"Running":false,"ExitCode":0,"StartedAt":"2026-11-01T08:00:00Z","FinishedAt":"2026-11-02T08:00:00Z"},"NetworkSettings":{"Ports":{}}}`)
	write(t, root+"/var/lib/docker/containers/"+db+"/hostconfig.json", `{"PortBindings":{"3306/tcp":[{"HostIp":"127.0.0.1","HostPort":"3307"}]},"Binds":["/srv/geheim:/x"]}`)
	// Podman rootful: einer läuft (cgroup libpod-<id>.scope), einer nicht
	write(t, root+"/var/lib/containers/storage/overlay-containers/containers.json", `[
		{"id":"`+pod+`","names":["grafana"],"image":"e0","metadata":"{\"image-name\":\"docker.io/grafana/grafana:11.3.0\",\"image-id\":\"e0\",\"name\":\"grafana\",\"created-at\":1730000000}"},
		{"id":"`+podStopped+`","names":["backup-job"],"metadata":"{\"image-name\":\"docker.io/library/alpine:3.20\",\"name\":\"backup-job\"}"},
		{"id":"zu-kurz","names":["x"]}]`)
	writeProc(t, root, fakeProc{pid: 900, ppid: 1, comm: "grafana", cgroup: "0::/machine.slice/libpod-" + pod + ".scope/container\n"})
	// LXC: einer läuft
	write(t, root+"/var/lib/lxc/build01/config", "lxc.include = /usr/share/lxc/config/debian.common.conf\nlxc.net.0.ipv4.address = 10.0.3.5/24\n")
	write(t, root+"/var/lib/lxc/old02/config", "lxc.include = /usr/share/lxc/config/ubuntu.common.conf\n")
	writeProc(t, root, fakeProc{pid: 950, ppid: 1, comm: "systemd", cgroup: "0::/lxc.payload.build01/init.scope\n"})

	c := &Collector{Root: root, now: time.Now}
	list, cut := c.readContainers()
	if cut || len(list) != 6 {
		t.Fatalf("%+v", list)
	}
	var got []string
	for _, x := range list {
		got = append(got, x.Engine+"/"+x.Name+"/"+x.State)
	}
	if strings.Join(got, " ") != "docker/shop-web-1/running lxc/build01/running podman/grafana/running docker/shop-db-1/exited lxc/old02/stopped podman/backup-job/stopped" {
		t.Fatalf("Reihenfolge/Zustand: %v", got)
	}
	w := list[0]
	if w.ComposeProject != "shop" || w.ComposeService != "web" || len(w.Ports) != 2 || w.Ports[0].HostPort != 5353 || w.Ports[0].Proto != "udp" ||
		w.Ports[1].ContainerPort != 80 || w.Ports[1].HostPort != 8080 || w.Ports[1].Proto != "tcp" {
		t.Errorf("Docker web: %+v", w)
	}
	if d := list[3]; d.ComposeService != "db" || len(d.Ports) != 1 || d.Ports[0].HostPort != 3307 || d.ExitCode == nil {
		t.Errorf("Docker db: %+v", d)
	}
	if g := list[2]; g.Image != "docker.io/grafana/grafana:11.3.0" {
		t.Errorf("Podman: %+v", g)
	}
	if l := list[1]; l.Image != "debian" {
		t.Errorf("LXC: %+v", l)
	}
	b, _ := json.Marshal(list)
	for _, bad := range []string{"geheim", "203.0.113.7", "127.0.0.1", "intern.example", "10.0.3.5", "traefik", "/srv"} {
		if strings.Contains(string(b), bad) {
			t.Errorf("%q gemeldet", bad)
		}
	}
}
