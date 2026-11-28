// Package agentapi ist der Client der Oberfläche für die lokale Schnittstelle des Dienstes
// (docs/AGENT-LOCAL-API.md): HTTP auf 127.0.0.1:47613 mit Token aus der Token-Datei.
//
// Die Oberfläche spricht ausschließlich über dieses Paket mit dem Dienst – nie direkt mit dem
// Polder-Server oder mit restic. Das Paket kennt keine GUI und ist deshalb ohne Wails testbar.
package agentapi

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"net"
	"net/http"
	"net/url"
	"os"
	"path"
	"path/filepath"
	"strings"
	"syscall"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/i18n"
)

// Standardadresse der lokalen Schnittstelle (wie client/internal/config).
const DefaultAddr = "127.0.0.1:47613"

// Arten, in denen der Dienst nicht erreichbar ist.
const (
	// KindNoToken: Token-Datei fehlt – Dienst nicht installiert oder noch nie gestartet.
	KindNoToken = "no_token"
	// KindTokenDenied: Token-Datei ist für diesen Benutzer nicht lesbar (falscher --gui-user).
	KindTokenDenied = "token_denied"
	// KindUnreachable: Port ist zu – der Dienst läuft nicht (oder die lokale Schnittstelle ist abgeschaltet).
	KindUnreachable = "unreachable"
	// KindRejected: Dienst lehnt das Token ab (401) – Token-Datei wurde ersetzt, Dienst alt.
	KindRejected = "rejected"
)

// UnavailableError: Der Dienst ist nicht nutzbar. Die Oberfläche zeigt dann die Fehlerseite.
type UnavailableError struct {
	Kind   string // KindNoToken, KindTokenDenied, KindUnreachable, KindRejected
	Detail string // technische Angabe (Pfad, Fehlermeldung) für die Fehlerseite
}

func (e *UnavailableError) Error() string {
	switch e.Kind {
	case KindNoToken:
		return i18n.T("agent.noToken")
	case KindTokenDenied:
		return i18n.T("agent.tokenDenied")
	case KindRejected:
		return i18n.T("agent.rejected")
	default:
		return i18n.T("agent.down")
	}
}

// ErrTimeout: Der Dienst hat auf einen (langen) Aufruf nicht rechtzeitig geantwortet.
var ErrTimeout = errors.New("the service did not respond in time")

// Reply ist die Antwort der lokalen Schnittstelle in der Form, in der die Oberfläche sie bekommt:
// Fehler des Dienstes (HTTP ≥ 400) sind keine Go-Fehler, sondern Status + Code + Meldung.
type Reply struct {
	Status     int             `json:"status"`
	Data       json.RawMessage `json:"data,omitempty"`
	Code       string          `json:"code,omitempty"`
	Message    string          `json:"message,omitempty"`
	RetryAfter int             `json:"retryAfter,omitempty"` // Sekunden (429)
}

// OK meldet, ob der Dienst die Anfrage angenommen hat.
func (r *Reply) OK() bool { return r.Status >= 200 && r.Status < 300 }

// Locator ermittelt Adresse und Token (Dateien werden bei jeder Anfrage frisch gelesen, damit ein
// neu erzeugtes Token ohne Neustart der Oberfläche greift).
type Locator interface {
	Addr() string
	Token() (string, error)
	TokenPath() string
}

// FileLocator liest das Token aus <Konfigurationsverzeichnis>/localapi.token und die Adresse
// aus config.json (localApi.addr).
type FileLocator struct {
	ConfigDir string
}

// TokenPath ist der Pfad der Token-Datei.
func (l FileLocator) TokenPath() string { return filepath.Join(l.ConfigDir, "localapi.token") }

// Addr liest localApi.addr aus config.json, sonst Standard.
func (l FileLocator) Addr() string {
	b, err := os.ReadFile(filepath.Join(l.ConfigDir, "config.json"))
	if err != nil {
		return DefaultAddr
	}
	var c struct {
		LocalAPI struct {
			Addr string `json:"addr"`
		} `json:"localApi"`
	}
	if json.Unmarshal(b, &c) != nil || strings.TrimSpace(c.LocalAPI.Addr) == "" {
		return DefaultAddr
	}
	return strings.TrimSpace(c.LocalAPI.Addr)
}

// Token liest die Token-Datei.
func (l FileLocator) Token() (string, error) {
	b, err := os.ReadFile(l.TokenPath())
	if err != nil {
		kind := KindTokenDenied
		if errors.Is(err, fs.ErrNotExist) {
			kind = KindNoToken
		}
		return "", &UnavailableError{Kind: kind, Detail: l.TokenPath()}
	}
	tok := strings.TrimSpace(string(b))
	if tok == "" {
		return "", &UnavailableError{Kind: KindNoToken, Detail: i18n.T("agent.tokenEmpty", "path", l.TokenPath())}
	}
	return tok, nil
}

// Client ruft die lokale Schnittstelle auf.
type Client struct {
	loc  Locator
	http *http.Client
	// Zeitgrenzen (nur für Tests änderbar)
	statusTimeout, slowTimeout time.Duration
}

// New erzeugt einen Client.
func New(loc Locator) *Client {
	return &Client{loc: loc, statusTimeout: defaultStatusTimeout, slowTimeout: defaultSlowTimeout, http: &http.Client{Transport: &http.Transport{
		Proxy:               nil, // nie über einen Proxy: es ist Loopback
		DialContext:         (&net.Dialer{Timeout: 3 * time.Second}).DialContext,
		DisableKeepAlives:   false,
		MaxIdleConnsPerHost: 2,
		IdleConnTimeout:     30 * time.Second,
	}}}
}

// Locator liefert den verwendeten Locator (für Hinweise auf der Fehlerseite).
func (c *Client) Locator() Locator { return c.loc }

// maxBody begrenzt Antworten (ein restic-ls eines riesigen Ordners ist die größte erwartete Antwort).
const maxBody = 64 << 20

// Zeitgrenzen je Art der Anfrage: Status schnell, alles andere kann restic/Server brauchen.
const (
	defaultStatusTimeout = 6 * time.Second
	defaultSlowTimeout   = 3 * time.Minute
)

// ValidatePath prüft, ob Methode und Pfad ein erlaubter Aufruf der lokalen Schnittstelle sind. Die
// Oberfläche reicht Pfade aus der Webansicht durch – hier wird sichergestellt, dass daraus nie
// etwas anderes als „/v1/…“ auf 127.0.0.1 wird.
func ValidatePath(method, p string) error {
	switch method {
	case http.MethodGet, http.MethodPost, http.MethodDelete:
	default:
		return fmt.Errorf("method %q not allowed", method)
	}
	if !strings.HasPrefix(p, "/v1/") || len(p) > 4096 {
		return errors.New("path must start with /v1/")
	}
	for _, r := range p {
		if r < 0x21 || r == 0x7f || r == '\\' || r == '#' {
			return errors.New("path contains invalid characters")
		}
	}
	u, err := url.Parse(p)
	if err != nil || u.Scheme != "" || u.Host != "" || u.User != nil {
		return errors.New("invalid path")
	}
	// auch codierte Punkte/Schrägstriche prüfen
	for _, seg := range strings.Split(u.Path, "/") {
		if seg == ".." || seg == "." {
			return errors.New("path contains . or ..")
		}
	}
	if strings.Contains(u.Path, "//") || path.Clean(u.Path) != strings.TrimSuffix(u.Path, "/") {
		return errors.New("path is not in normal form")
	}
	return nil
}

// Do ruft einen Endpunkt auf. body ist JSON (oder leer). Ein *UnavailableError bedeutet „Dienst
// nicht nutzbar“; Fehler des Dienstes stehen in der Reply (Status ≥ 400).
func (c *Client) Do(ctx context.Context, method, p string, body json.RawMessage) (*Reply, error) {
	if err := ValidatePath(method, p); err != nil {
		return nil, err
	}
	timeout := c.slowTimeout
	if p == "/v1/status" {
		timeout = c.statusTimeout
	}
	ctx, cancel := context.WithTimeout(ctx, timeout)
	defer cancel()

	rep, err := c.once(ctx, method, p, body)
	var ue *UnavailableError
	if errors.As(err, &ue) && ue.Kind == KindRejected {
		// Token wurde vielleicht gerade neu erzeugt (Dienst neu gestartet): einmal wiederholen.
		return c.once(ctx, method, p, body)
	}
	return rep, err
}

func (c *Client) once(ctx context.Context, method, p string, body json.RawMessage) (*Reply, error) {
	tok, err := c.loc.Token()
	if err != nil {
		return nil, err
	}
	var rd io.Reader
	if len(bytes.TrimSpace(body)) > 0 {
		rd = bytes.NewReader(body)
	}
	req, err := http.NewRequestWithContext(ctx, method, "http://"+c.loc.Addr()+p, rd)
	if err != nil {
		return nil, err
	}
	req.Header.Set("Authorization", "Bearer "+tok)
	req.Header.Set("Accept", "application/json")
	if rd != nil {
		req.Header.Set("Content-Type", "application/json")
	}
	resp, err := c.http.Do(req)
	if err != nil {
		if errors.Is(ctx.Err(), context.Canceled) {
			return nil, ctx.Err()
		}
		// Lange Aufrufe (restic liest ein Repository) dürfen scheitern, ohne dass der Dienst als „aus“ gilt;
		// nur bei der schnellen Zustandsabfrage heißt Zeitüberschreitung „Dienst antwortet nicht“.
		if errors.Is(ctx.Err(), context.DeadlineExceeded) && p != "/v1/status" {
			return nil, ErrTimeout
		}
		return nil, &UnavailableError{Kind: KindUnreachable, Detail: simplifyNetErr(err)}
	}
	defer resp.Body.Close()
	raw, err := io.ReadAll(io.LimitReader(resp.Body, maxBody))
	if err != nil {
		return nil, &UnavailableError{Kind: KindUnreachable, Detail: simplifyNetErr(err)}
	}
	rep := &Reply{Status: resp.StatusCode}
	if resp.StatusCode >= 400 {
		var e struct {
			Error struct {
				Code    string `json:"code"`
				Message string `json:"message"`
			} `json:"error"`
		}
		_ = json.Unmarshal(raw, &e)
		rep.Code, rep.Message = e.Error.Code, e.Error.Message
		if rep.Message == "" {
			rep.Message = i18n.T("agent.httpStatus", "status", resp.StatusCode)
		}
		if resp.StatusCode == http.StatusUnauthorized {
			return nil, &UnavailableError{Kind: KindRejected, Detail: rep.Message}
		}
		if ra := resp.Header.Get("Retry-After"); ra != "" {
			var n int
			if _, err := fmt.Sscanf(ra, "%d", &n); err == nil && n > 0 {
				rep.RetryAfter = n
			}
		}
		return rep, nil
	}
	if len(bytes.TrimSpace(raw)) > 0 && json.Valid(raw) {
		rep.Data = json.RawMessage(raw)
	}
	return rep, nil
}

// simplifyNetErr kürzt Netzwerkfehler auf etwas Lesbares („Verbindung abgelehnt“).
func simplifyNetErr(err error) string {
	switch {
	case errors.Is(err, syscall.ECONNREFUSED):
		return i18n.T("agent.refused")
	case errors.Is(err, context.DeadlineExceeded):
		return i18n.T("agent.timedOut")
	}
	var ne net.Error
	if errors.As(err, &ne) && ne.Timeout() {
		return i18n.T("agent.timedOut")
	}
	msg := err.Error()
	// Windows: „connectex: No connection could be made because the target machine actively refused it.“
	if strings.Contains(msg, "actively refused") || strings.Contains(msg, "refused") {
		return i18n.T("agent.refused")
	}
	return msg
}
