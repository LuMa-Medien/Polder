package serverops

import (
	"bytes"
	"crypto/sha256"
	"crypto/x509"
	"encoding/hex"
	"encoding/pem"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
	"unicode"

	"github.com/LuMa-Medien/polder/client/internal/api"
)

// TLS: Zertifikate, die nginx bzw. Apache laut **aktiver** Konfiguration verwenden (ssl_certificate,
// SSLCertificateFile), dazu die von certbot verwalteten (/etc/letsencrypt/live/<Name>/cert.pem mit
// renewal/<Name>.conf). Aktiv heißt: nginx.conf und dessen include-Ziele; bei Apache apache2.conf, ports.conf,
// conf-enabled/, mods-enabled/, sites-enabled/ und deren Include/IncludeOptional (Links nur innerhalb des
// Konfigurationsverzeichnisses); dazu wie bisher die Plesk-Verzeichnisse /etc/nginx/plesk.conf.d bzw.
// /etc/apache2/plesk.conf.d. Dateien in sites-available/conf-available ohne Link zählen nicht.
// Gemeldet werden Anzahl, frühestes Ablaufdatum und dessen Domain, in den Details je Zertifikat die
// öffentlichen Angaben. Nur lesen; Größen und Anzahlen begrenzt; private Schlüssel werden nie gemeldet.
const (
	maxConfFiles    = 5000
	maxConfSize     = 1 << 20
	maxCertFiles    = 1000
	maxCertSize     = 1 << 20
	maxConfDepth    = 6
	maxIncludeDepth = 10
	// Grenzen der Details
	maxTLSDetails   = 500
	maxCertNames    = 100
	maxCertFilesRep = 20
	maxErrorLogs    = 500
)

// certPaths ergänzt die von certbot verwalteten Zertifikate (live/<Name>/cert.pem mit renewal/<Name>.conf).
func certPaths(root string, w *webConf) []string {
	live, _ := filepath.Glob(root + "/etc/letsencrypt/live/*/cert.pem")
	sort.Strings(live)
	for _, p := range live {
		if certbotName(root, p) != "" {
			w.addCert(p, "")
		}
	}
	return w.certs
}

var certbotNameRe = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9._-]{0,252}$`)

// certbotName: <Name>, wenn p unter /etc/letsencrypt/live/<Name>/ liegt und certbot ihn verwaltet (renewal-Datei).
func certbotName(root, p string) string {
	rel, ok := strings.CutPrefix(p, root+"/etc/letsencrypt/live/")
	if !ok {
		return ""
	}
	name, _, ok := strings.Cut(rel, "/")
	if !ok || !certbotNameRe.MatchString(name) {
		return ""
	}
	if fi, err := os.Stat(root + "/etc/letsencrypt/renewal/" + name + ".conf"); err != nil || !fi.Mode().IsRegular() {
		return ""
	}
	return name
}

// readRegular liest eine reguläre Datei bis max Bytes (größere, Geräte, FIFOs … → Fehler).
func readRegular(path string, max int64) ([]byte, error) {
	f, err := openFile(path)
	if err != nil {
		return nil, err
	}
	defer f.Close()
	fi, err := f.Stat()
	if err != nil || !fi.Mode().IsRegular() || fi.Size() > max {
		return nil, errors.New("keine reguläre Datei bzw. zu groß")
	}
	return io.ReadAll(io.LimitReader(f, max))
}

var (
	pemCertBegin = []byte("-----BEGIN CERTIFICATE-----")
	pemCertEnd   = []byte("-----END CERTIFICATE-----")
)

// leafCert liest das erste Zertifikat einer PEM-Datei. Enthält die Datei auch einen privaten Schlüssel (Plesk),
// wird nur der Zertifikatsteil ausgewertet: Alles außerhalb von BEGIN/END CERTIFICATE wird verworfen und der
// Lesepuffer danach überschrieben – Schlüssel werden weder dekodiert noch gemeldet.
func leafCert(path string) *x509.Certificate {
	b, err := readRegular(path, maxCertSize)
	if err != nil {
		return nil
	}
	defer clear(b)
	for {
		i := bytes.Index(b, pemCertBegin)
		if i < 0 {
			return nil
		}
		j := bytes.Index(b[i:], pemCertEnd)
		if j < 0 {
			return nil
		}
		blkText := b[i : i+j+len(pemCertEnd)]
		b = b[i+j+len(pemCertEnd):]
		blk, _ := pem.Decode(blkText)
		if blk == nil || blk.Type != "CERTIFICATE" {
			continue
		}
		c, err := x509.ParseCertificate(blk.Bytes)
		// Kette ohne Blatt (erstes Zertifikat eine Zwischen-CA) zählt nicht; selbstsignierte Zertifikate
		// (openssl req -x509 setzt oft CA:TRUE) schon
		if err != nil || (c.IsCA && !selfSigned(c)) {
			return nil
		}
		return c
	}
}

// selfSigned: Aussteller = Inhaber und die Signatur passt zum eigenen Schlüssel (CheckSignatureFrom verlangt eine
// CA und passt daher nicht für Snakeoil-Zertifikate ohne CA-Kennzeichen).
func selfSigned(c *x509.Certificate) bool {
	return bytes.Equal(c.RawIssuer, c.RawSubject) && c.CheckSignature(c.SignatureAlgorithm, c.RawTBSCertificate, c.Signature) == nil
}

// collectTLS: Anzahl verschiedener Zertifikate, frühestes Ablaufdatum und dessen Domain (ohne Zertifikate nil)
// sowie die Details je Zertifikat (nach Ablauf sortiert, höchstens 500; cut = gekürzt).
func collectTLS(root string, w *webConf) (*api.TLSReport, []api.TLSCertDetail, bool) {
	if w == nil {
		w = scanWebConf(root)
	}
	paths := certPaths(root, w)
	if len(paths) == 0 {
		return nil, nil, false
	}
	byFP := map[[32]byte]*api.TLSCertDetail{}
	files := map[[32]byte][]string{} // alle Pfade je Zertifikat (mit root)
	var order [][32]byte
	rep := &api.TLSReport{}
	for _, p := range paths {
		c := leafCert(p)
		if c == nil {
			continue
		}
		fp := sha256.Sum256(c.Raw)
		d := byFP[fp]
		if d == nil {
			d = certDetail(c, fp)
			byFP[fp] = d
			order = append(order, fp)
			rep.Certificates++
			if rep.EarliestExpiry == nil || c.NotAfter.Before(*rep.EarliestExpiry) {
				t := c.NotAfter.UTC()
				rep.EarliestExpiry = &t
				rep.Domain = certDomain(c)
			}
		}
		files[fp] = append(files[fp], p)
		if len(d.Files) < maxCertFilesRep {
			d.Files = append(d.Files, strings.TrimPrefix(p, root))
		}
		if n := certbotName(root, p); n != "" && d.CertbotName == nil {
			d.CertbotName = &n
		}
	}
	if rep.Certificates == 0 {
		return nil, nil, false
	}
	cut := false
	details := make([]api.TLSCertDetail, 0, len(order))
	for _, fp := range order {
		d := byFP[fp]
		sort.Strings(d.Files)
		var more bool
		d.UsedIn, more = usedIn(root, w.refs, files[fp])
		cut = cut || more
		// usedBy: nur aktive Nutzung
		for _, u := range d.UsedIn {
			if u.Active && !contains(d.UsedBy, u.Server) {
				d.UsedBy = append(d.UsedBy, u.Server)
			}
		}
		for _, p := range files[fp] {
			for srv := range w.usedBy[p] {
				if !contains(d.UsedBy, srv) {
					d.UsedBy = append(d.UsedBy, srv)
				}
			}
		}
		sort.Strings(d.UsedBy)
		details = append(details, *d)
	}
	sort.SliceStable(details, func(i, j int) bool {
		if !details[i].NotAfter.Equal(details[j].NotAfter) {
			return details[i].NotAfter.Before(details[j].NotAfter)
		}
		return details[i].Fingerprint < details[j].Fingerprint
	})
	if len(details) > maxTLSDetails {
		details, cut = details[:maxTLSDetails], true
	}
	return rep, details, cut
}

// usedIn: alle Blöcke (aktive und inaktive), die eine der Zertifikatsdateien eintragen oder einen Schlüssel, der
// irgendwo zusammen mit dem Zertifikat eingetragen ist bzw. im selben certbot-Verzeichnis liegt (wer den
// Schlüssel nutzt, ist vom Löschen genauso betroffen). Aktive zuerst, höchstens maxUsedIn (more = gekürzt).
func usedIn(root string, refs []confRef, certFiles []string) ([]api.TLSUsage, bool) {
	isCert := map[string]bool{}
	liveDirs := map[string]bool{}
	for _, p := range certFiles {
		isCert[p] = true
		if certbotName(root, p) != "" || strings.HasPrefix(p, root+"/etc/letsencrypt/live/") {
			liveDirs[filepath.Dir(p)] = true
		}
	}
	keys := map[string]bool{}
	for _, r := range refs {
		for _, c := range r.certs {
			if isCert[c] {
				for _, k := range r.keys {
					keys[k] = true
				}
			}
		}
	}
	out := []api.TLSUsage{}
	seen := map[string]bool{}
	for _, r := range refs {
		hit := false
		for _, c := range r.certs {
			hit = hit || isCert[c]
		}
		for _, k := range r.keys {
			hit = hit || keys[k] || liveDirs[filepath.Dir(k)]
		}
		if !hit {
			continue
		}
		names := append([]string{}, r.names...)
		id := fmt.Sprintf("%s|%s|%v|%s", r.server, r.config, r.active, strings.Join(names, ","))
		if seen[id] {
			continue
		}
		seen[id] = true
		out = append(out, api.TLSUsage{Server: r.server, Config: cleanText(r.config, 512), ServerNames: names, Active: r.active})
	}
	sort.SliceStable(out, func(i, j int) bool {
		if out[i].Active != out[j].Active {
			return out[i].Active
		}
		return out[i].Config < out[j].Config
	})
	if len(out) > maxUsedIn {
		return out[:maxUsedIn], true
	}
	return out, false
}

func certDetail(c *x509.Certificate, fp [32]byte) *api.TLSCertDetail {
	d := &api.TLSCertDetail{Names: []string{}, NotAfter: c.NotAfter.UTC(), NotBefore: c.NotBefore.UTC(),
		Issuer: cleanText(firstNonEmpty(c.Issuer.CommonName, first(c.Issuer.Organization)), 200), SelfSigned: selfSigned(c),
		Files: []string{}, UsedBy: []string{}, UsedIn: []api.TLSUsage{}, Fingerprint: hex.EncodeToString(fp[:])}
	names := c.DNSNames
	if len(names) == 0 {
		names = []string{c.Subject.CommonName}
	}
	for _, n := range names {
		n = strings.ToLower(n)
		if len(n) <= 253 && domainRe.MatchString(n) && !contains(d.Names, n) && len(d.Names) < maxCertNames {
			d.Names = append(d.Names, n)
		}
	}
	return d
}

var domainRe = regexp.MustCompile(`^(\*\.)?[A-Za-z0-9_](?:[A-Za-z0-9_.-]*[A-Za-z0-9])?$`)

// certDomain: erster DNS-Name, sonst Common Name (nur gültige Hostnamen).
func certDomain(c *x509.Certificate) string {
	for _, n := range append(append([]string(nil), c.DNSNames...), c.Subject.CommonName) {
		if len(n) <= 253 && domainRe.MatchString(n) {
			return strings.ToLower(n)
		}
	}
	return ""
}

// cleanText: nur druckbare Zeichen (Steuerzeichen → Leerzeichen), höchstens max Zeichen.
func cleanText(s string, max int) string {
	s = strings.Map(func(r rune) rune {
		if !unicode.IsPrint(r) {
			return ' '
		}
		return r
	}, s)
	s = strings.TrimSpace(s)
	if r := []rune(s); len(r) > max {
		s = string(r[:max])
	}
	return s
}

func contains(list []string, v string) bool {
	for _, x := range list {
		if x == v {
			return true
		}
	}
	return false
}

func first(list []string) string {
	if len(list) == 0 {
		return ""
	}
	return list[0]
}

func firstNonEmpty(a, b string) string {
	if a != "" {
		return a
	}
	return b
}
