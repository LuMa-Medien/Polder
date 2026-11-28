package serverops

import (
	"bufio"
	"encoding/binary"
	"encoding/hex"
	"io"
	"net/netip"
	"os"
	"sort"
	"strconv"
	"strings"

	"github.com/LuMa-Medien/polder/client/internal/api"
)

// Offene Ports (runtime.ports): lauschende Sockets aus /proc/net/{tcp,tcp6,udp,udp6} – nur TCP im Zustand LISTEN
// und nicht verbundene UDP-Sockets, gemeldet wird nur die Bind-Adresse und der Port, nie eine Gegenstelle. Den
// Prozess liefert die Socket-Inode in /proc/<pid>/fd (readlink „socket:[Inode]“), dazu Programmname (comm),
// Benutzer und Gruppe wie bei den Prozessen (Unit, Container, Pool) – keine Befehlszeilen. Nur lesend; sieht nur
// den Netzwerk-Namensraum des Agents (Ports in Containern mit eigenem Namensraum erscheinen über docker-proxy).
const (
	maxPorts      = 200
	maxProcNetLen = 8 << 20
	// maxFdScan: höchstens so viele Einträge in /proc/<pid>/fd insgesamt prüfen (bounded)
	maxFdScan = 500_000
)

// sockEntry: ein lauschender Socket.
type sockEntry struct {
	proto string // tcp | udp
	addr  netip.Addr
	port  int
	inode uint64
	uid   int
}

// readProcNet liest eine Tabelle aus /proc/net zeilenweise (höchstens maxProcNetLen Bytes – auf Servern mit vielen
// Verbindungen ist sie groß; lauschende TCP-Sockets listet der Kernel zuerst).
func readProcNet(path, proto string) []sockEntry {
	f, err := os.Open(path)
	if err != nil {
		return nil
	}
	defer f.Close()
	return parseProcNet(io.LimitReader(f, maxProcNetLen), proto)
}

// parseProcNet liest eine Tabelle aus /proc/net (tcp/tcp6/udp/udp6) und liefert die lauschenden Sockets.
func parseProcNet(r io.Reader, proto string) []sockEntry {
	var out []sockEntry
	sc := bufio.NewScanner(r)
	sc.Buffer(make([]byte, 0, 4096), 64<<10)
	for i := 0; sc.Scan(); i++ {
		f := strings.Fields(sc.Text())
		if i == 0 || len(f) < 10 {
			continue
		}
		st := f[3]
		local, lport, ok := parseHexAddr(f[1])
		if !ok {
			continue
		}
		_, rport, ok := parseHexAddr(f[2])
		if !ok {
			continue
		}
		switch proto {
		case "tcp":
			if st != "0A" { // LISTEN
				continue
			}
		case "udp":
			if st != "07" || rport != 0 { // nicht verbunden
				continue
			}
		default:
			continue
		}
		inode, err := strconv.ParseUint(f[9], 10, 64)
		if err != nil || inode == 0 {
			continue
		}
		uid, err := strconv.Atoi(f[7])
		if err != nil {
			uid = -1
		}
		out = append(out, sockEntry{proto: proto, addr: local, port: lport, inode: inode, uid: uid})
	}
	return out
}

// parseHexAddr: „0100007F:0016“ (IPv4) bzw. 32 Hex-Zeichen (IPv6, vier 32-Bit-Wörter in Byte-Reihenfolge des
// Rechners) mit Port (in Netzwerk-Reihenfolge als Hex-Zahl).
func parseHexAddr(s string) (netip.Addr, int, bool) {
	a, p, ok := strings.Cut(s, ":")
	if !ok {
		return netip.Addr{}, 0, false
	}
	port, err := strconv.ParseUint(p, 16, 16)
	if err != nil {
		return netip.Addr{}, 0, false
	}
	raw, err := hex.DecodeString(a)
	if err != nil || (len(raw) != 4 && len(raw) != 16) {
		return netip.Addr{}, 0, false
	}
	b := make([]byte, len(raw))
	for i := 0; i < len(raw); i += 4 {
		// jedes Wort hat der Kernel als %08X einer Zahl in Rechner-Reihenfolge geschrieben
		binary.NativeEndian.PutUint32(b[i:], binary.BigEndian.Uint32(raw[i:]))
	}
	var addr netip.Addr
	if len(b) == 4 {
		addr = netip.AddrFrom4([4]byte(b))
	} else {
		addr = netip.AddrFrom16([16]byte(b))
	}
	return addr, int(port), true
}

// socketOwners ordnet Socket-Inodes einem Prozess zu (/proc/<pid>/fd/* → „socket:[Inode]“); hört auf, sobald alle
// gefunden sind oder maxFdScan Einträge geprüft wurden.
func socketOwners(proc string, want map[uint64]bool) map[uint64]int {
	out := map[uint64]int{}
	entries, err := os.ReadDir(proc)
	if err != nil || len(want) == 0 {
		return out
	}
	scanned := 0
	for _, e := range entries {
		pid, err := strconv.Atoi(e.Name())
		if err != nil || pid <= 0 {
			continue
		}
		dir := proc + "/" + e.Name() + "/fd"
		fds, err := os.ReadDir(dir)
		if err != nil {
			continue
		}
		for _, fd := range fds {
			scanned++
			link, err := os.Readlink(dir + "/" + fd.Name())
			if err != nil {
				continue
			}
			rest, ok := strings.CutPrefix(link, "socket:[")
			if !ok {
				continue
			}
			ino, err := strconv.ParseUint(strings.TrimSuffix(rest, "]"), 10, 64)
			if err != nil || !want[ino] {
				continue
			}
			if _, seen := out[ino]; !seen {
				out[ino] = pid
			}
		}
		if len(out) >= len(want) || scanned >= maxFdScan {
			break
		}
	}
	return out
}

// listenPorts liest die lauschenden Sockets und ordnet ihnen Prozess, Benutzer und Gruppe zu (nur aus TickMinute).
func (c *Collector) listenPorts() ([]api.ListenPort, bool) {
	proc := c.Root + "/proc"
	var socks []sockEntry
	for _, t := range []struct{ file, proto string }{{"tcp", "tcp"}, {"tcp6", "tcp"}, {"udp", "udp"}, {"udp6", "udp"}} {
		socks = append(socks, readProcNet(proc+"/net/"+t.file, t.proto)...)
	}
	// je Protokoll, Adresse und Port nur einmal (SO_REUSEPORT: mehrere Sockets derselben Adresse)
	seen := map[string]bool{}
	want := map[uint64]bool{}
	uniq := socks[:0]
	for _, s := range socks {
		k := s.proto + " " + s.addr.String() + " " + strconv.Itoa(s.port)
		if seen[k] {
			continue
		}
		seen[k] = true
		want[s.inode] = true
		uniq = append(uniq, s)
	}
	socks = uniq
	sort.Slice(socks, func(i, j int) bool {
		a, b := socks[i], socks[j]
		if a.port != b.port {
			return a.port < b.port
		}
		if a.proto != b.proto {
			return a.proto < b.proto
		}
		return a.addr.Less(b.addr)
	})
	truncated := false
	if len(socks) > maxPorts {
		socks, truncated = socks[:maxPorts], true
	}
	owners := socketOwners(proc, want)
	out := make([]api.ListenPort, 0, len(socks))
	for _, s := range socks {
		p := api.ListenPort{Proto: s.proto, Address: s.addr.Unmap().String(), Port: s.port, User: c.procs.userName(s.uid)}
		if pid, ok := owners[s.inode]; ok {
			pp := pid
			p.PID = &pp
			dir := proc + "/" + strconv.Itoa(pid)
			if info, ok := parseProcStat(readSmall(dir+"/stat", 2048)); ok {
				info.pid = pid
				p.Process = info.comm
				p.Kind, p.Group = c.classify(info, dir)
				if p.Kind == KindOther && p.Group == info.comm {
					p.Kind, p.Group = "", ""
				}
			}
			if u := c.procs.userName(statusUID(readSmall(dir+"/status", 4096))); u != "" {
				p.User = u
			}
		}
		out = append(out, p)
	}
	return out, truncated
}
