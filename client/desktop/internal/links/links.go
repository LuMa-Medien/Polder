// Package links prüft Adressen, die die Oberfläche im Browser öffnen darf.
package links

import (
	"errors"
	"net"
	"net/url"
	"strings"
)

// Check erlaubt nur Adressen auf einem der Polder-Server (serverURLs: konfigurierter Server, Server einer
// laufenden Kopplung). Die Links stammen aus Antworten des Servers bzw. des Dienstes; ein beliebiges Ziel
// (anderer Host, file:, javascript:, eigene URL-Schemata) soll so nicht geöffnet werden. https Pflicht,
// http nur für einen Server auf 127.0.0.1/localhost (Entwicklung).
func Check(raw string, serverURLs ...string) (*url.URL, error) {
	u, err := url.Parse(raw)
	if err != nil || u.Host == "" || u.User != nil {
		return nil, errors.New("invalid address")
	}
	if u.Scheme != "https" && !(u.Scheme == "http" && loopback(u.Hostname())) {
		return nil, errors.New("only https addresses of the Polder server can be opened")
	}
	for _, s := range serverURLs {
		su, err := url.Parse(strings.TrimSpace(s))
		if err != nil || su.Host == "" {
			continue
		}
		if strings.EqualFold(su.Host, u.Host) && (su.Scheme == u.Scheme || u.Scheme == "https") {
			return u, nil
		}
	}
	return nil, errors.New("only addresses of the Polder server can be opened")
}

func loopback(host string) bool {
	if strings.EqualFold(host, "localhost") {
		return true
	}
	ip := net.ParseIP(host)
	return ip != nil && ip.IsLoopback()
}
