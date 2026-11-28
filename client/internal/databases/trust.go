package databases

import (
	"bufio"
	"os"
	"os/user"
	"strconv"
	"strings"
)

// Der Agent meldet sich als root mit Zugangsdaten an (manuell, Plesk, /root/.my.cnf, debian.cnf, peer).
// Sockets unter /tmp und Ports über 1024 kann aber jeder lokale Benutzer selbst bereitstellen, wenn dort
// gerade keine Datenbank läuft: ein eigener „Server“ bekäme die Zugangsdaten (caching_sha2_password schickt
// das Passwort über Unix-Sockets im Klartext) oder könnte dem MySQL-Client per LOAD DATA LOCAL INFILE
// Dateien abverlangen. Deshalb nur Sockets und lauschende Ports von root oder einem Dienstkonto der
// Datenbanken.

// serviceAccounts sind die Konten, unter denen Datenbank-Server üblicherweise laufen.
var serviceAccounts = []string{"mysql", "mariadb", "postgres"}

func trustedUIDs() map[uint32]bool {
	ids := map[uint32]bool{0: true}
	for _, name := range serviceAccounts {
		if u, err := user.Lookup(name); err == nil {
			if n, err := strconv.ParseUint(u.Uid, 10, 32); err == nil {
				ids[uint32(n)] = true
			}
		}
	}
	return ids
}

// trustSocket: gehört der Socket (bzw. die Datei, auf die er zeigt) root oder einem Dienstkonto?
func (d *Detector) trustSocket(path string) bool {
	if d.TrustSocket != nil {
		return d.TrustSocket(path)
	}
	if d.Root != "" {
		return true // nachgebaute Dateien (Tests)
	}
	fi, err := os.Stat(path)
	if err != nil {
		return false
	}
	uid, ok := fileUID(fi)
	return ok && trustedUIDs()[uid]
}

// trustPort: lauscht auf 127.0.0.1:port ausschließlich ein Prozess von root oder einem Dienstkonto?
func (d *Detector) trustPort(port int) bool {
	if d.TrustPort != nil {
		return d.TrustPort(port)
	}
	if d.Root != "" {
		return true
	}
	uids := listenerUIDs("/proc/net/tcp", port, []string{"0100007F", "00000000"})
	uids = append(uids, listenerUIDs("/proc/net/tcp6", port, []string{
		"00000000000000000000000000000000", "00000000000000000000000001000000", "0000000000000000FFFF00000100007F"})...)
	if len(uids) == 0 {
		return false
	}
	trusted := trustedUIDs()
	for _, u := range uids {
		if !trusted[u] {
			return false
		}
	}
	return true
}

// listenerUIDs liest die Besitzer lauschender Sockets (Zustand 0A) auf port aus /proc/net/tcp{,6}.
func listenerUIDs(file string, port int, addrs []string) []uint32 {
	f, err := os.Open(file)
	if err != nil {
		return nil
	}
	defer f.Close()
	var out []uint32
	sc := bufio.NewScanner(f)
	for sc.Scan() {
		fl := strings.Fields(sc.Text())
		if len(fl) < 8 || fl[3] != "0A" {
			continue
		}
		addr, p, ok := strings.Cut(fl[1], ":")
		if !ok {
			continue
		}
		if n, err := strconv.ParseUint(p, 16, 16); err != nil || int(n) != port {
			continue
		}
		match := false
		for _, a := range addrs {
			match = match || strings.EqualFold(addr, a)
		}
		if !match {
			continue
		}
		if uid, err := strconv.ParseUint(fl[7], 10, 32); err == nil {
			out = append(out, uint32(uid))
		}
	}
	return out
}
