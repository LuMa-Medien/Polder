// Package api ist der HTTP-Client für die Polder-API v1 (docs/API.md, Abschnitte „Dateien“
// und „Geräte und Backups“). Er kennt nur die Endpunkte, die der Agent braucht.
package api

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/url"
	"strconv"
	"strings"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/version"
)

// Error ist ein Fehler im API-Format { "error": { "code", "message", … } }.
type Error struct {
	Status           int
	Code             string
	Message          string
	Offset           *int64 // offset_mismatch
	ExistingID       string // name_exists
	CurrentVersionID string // version_conflict
	State            string // Kopplung: expired
	RetryAfter       time.Duration
}

func (e *Error) Error() string {
	if e.Message != "" {
		return fmt.Sprintf("%s (HTTP %d, %s)", e.Message, e.Status, e.Code)
	}
	return fmt.Sprintf("HTTP %d (%s)", e.Status, e.Code)
}

// AsError liefert den API-Fehler, falls err einer ist.
func AsError(err error) (*Error, bool) {
	var e *Error
	if errors.As(err, &e) {
		return e, true
	}
	return nil, false
}

// IsCode prüft den Fehlercode.
func IsCode(err error, code string) bool {
	e, ok := AsError(err)
	return ok && e.Code == code
}

// IsStatus prüft den HTTP-Status.
func IsStatus(err error, status int) bool {
	e, ok := AsError(err)
	return ok && e.Status == status
}

// IsUnauthorized: Token ungültig oder widerrufen.
func IsUnauthorized(err error) bool { return IsStatus(err, http.StatusUnauthorized) }

// IsNotFound: gibt es nicht (oder gehört jemand anderem).
func IsNotFound(err error) bool { return IsStatus(err, http.StatusNotFound) }

// IsTemporary: Netzwerkfehler, 5xx, 429 – später erneut versuchen.
func IsTemporary(err error) bool {
	if err == nil {
		return false
	}
	if e, ok := AsError(err); ok {
		return e.Status >= 500 || e.Status == http.StatusTooManyRequests
	}
	var ne net.Error
	if errors.As(err, &ne) {
		return true
	}
	return !errors.Is(err, context.Canceled)
}

// Client spricht mit dem Polder-Server.
type Client struct {
	ServerURL string // z. B. https://polder.example.org
	Token     string // Bearer-Token (lmc_…), leer für Kopplung
	HTTP      *http.Client
	// CallTimeout begrenzt einfache JSON-Aufrufe (Standard 90 s).
	CallTimeout time.Duration
}

// New erzeugt einen Client. TLS wird immer geprüft (Systemzertifikate, kein InsecureSkipVerify);
// Weiterleitungen folgt er nur innerhalb des Servers (gleiches Schema, Host und Port) – das Token geht
// nie an einen anderen Host.
func New(serverURL, token string) *Client {
	tr := http.DefaultTransport.(*http.Transport).Clone()
	tr.ResponseHeaderTimeout = 10 * time.Minute
	tr.MaxIdleConnsPerHost = 4
	return &Client{
		ServerURL:   strings.TrimRight(serverURL, "/"),
		Token:       token,
		HTTP:        &http.Client{Transport: tr, CheckRedirect: sameOriginRedirect},
		CallTimeout: 90 * time.Second,
	}
}

// sameOriginRedirect lässt nur Weiterleitungen auf denselben Server zu.
func sameOriginRedirect(req *http.Request, via []*http.Request) error {
	if len(via) >= 5 {
		return errors.New("zu viele Weiterleitungen")
	}
	if first := via[0].URL; !SameOrigin(req.URL, first) {
		return fmt.Errorf("Weiterleitung von %s nach %s abgelehnt (nur innerhalb des Polder-Servers)", first.Host, req.URL.Host)
	}
	return nil
}

// SameOrigin vergleicht Schema, Host und Port zweier Adressen.
func SameOrigin(a, b *url.URL) bool {
	return a != nil && b != nil && strings.EqualFold(a.Scheme, b.Scheme) && strings.EqualFold(a.Host, b.Host)
}

// ErrInsecureServer: Token über http an einen fremden Rechner – wird nicht gesendet.
var ErrInsecureServer = errors.New("Server-Adresse muss mit https:// beginnen (http nur für einen Server auf diesem Rechner)")

// checkTransport: Mit Token nur über https (http nur zu einem Server auf diesem Rechner).
func (c *Client) checkTransport(u *url.URL) error {
	if c.Token == "" || u.Scheme == "https" {
		return nil
	}
	if h := u.Hostname(); u.Scheme == "http" && (strings.EqualFold(h, "localhost") || isLoopbackIP(h)) {
		return nil
	}
	return ErrInsecureServer
}

func isLoopbackIP(h string) bool {
	ip := net.ParseIP(h)
	return ip != nil && ip.IsLoopback()
}

// Base ist die API-Basis-URL.
func (c *Client) Base() string { return c.ServerURL + "/api/v1" }

func (c *Client) newRequest(ctx context.Context, method, path string, body io.Reader) (*http.Request, error) {
	req, err := http.NewRequestWithContext(ctx, method, c.Base()+path, body)
	if err != nil {
		return nil, err
	}
	if err := c.checkTransport(req.URL); err != nil {
		return nil, err
	}
	req.Header.Set("User-Agent", version.UserAgent())
	req.Header.Set("Accept", "application/json")
	if c.Token != "" {
		req.Header.Set("Authorization", "Bearer "+c.Token)
	}
	return req, nil
}

// do sendet eine JSON-Anfrage und dekodiert die Antwort nach out (falls nicht nil).
func (c *Client) do(ctx context.Context, method, path string, in, out any) (int, error) {
	if c.CallTimeout > 0 {
		if _, ok := ctx.Deadline(); !ok {
			var cancel context.CancelFunc
			ctx, cancel = context.WithTimeout(ctx, c.CallTimeout)
			defer cancel()
		}
	}
	var body io.Reader
	if in != nil {
		b, err := json.Marshal(in)
		if err != nil {
			return 0, err
		}
		body = bytes.NewReader(b)
	}
	req, err := c.newRequest(ctx, method, path, body)
	if err != nil {
		return 0, err
	}
	if in != nil {
		req.Header.Set("Content-Type", "application/json")
	}
	resp, err := c.HTTP.Do(req)
	if err != nil {
		return 0, err
	}
	defer resp.Body.Close()
	if resp.StatusCode >= 400 {
		return resp.StatusCode, parseError(resp)
	}
	if out != nil && resp.StatusCode != http.StatusNoContent {
		if err := json.NewDecoder(io.LimitReader(resp.Body, 64<<20)).Decode(out); err != nil {
			return resp.StatusCode, fmt.Errorf("Antwort von %s %s nicht lesbar: %w", method, path, err)
		}
	} else {
		_, _ = io.Copy(io.Discard, io.LimitReader(resp.Body, 1<<20))
	}
	return resp.StatusCode, nil
}

// parseError liest den Fehler-Body; ohne JSON bleibt der HTTP-Status.
func parseError(resp *http.Response) error {
	e := &Error{Status: resp.StatusCode, Code: "http_" + strconv.Itoa(resp.StatusCode)}
	if ra := resp.Header.Get("Retry-After"); ra != "" {
		if s, err := strconv.Atoi(ra); err == nil {
			e.RetryAfter = time.Duration(s) * time.Second
		}
	}
	b, _ := io.ReadAll(io.LimitReader(resp.Body, 1<<20))
	var raw struct {
		Error *struct {
			Code             string `json:"code"`
			Message          string `json:"message"`
			Offset           *int64 `json:"offset"`
			ExistingID       string `json:"existingId"`
			CurrentVersionID string `json:"currentVersionId"`
		} `json:"error"`
		State            string `json:"state"`
		Offset           *int64 `json:"offset"`
		ExistingID       string `json:"existingId"`
		CurrentVersionID string `json:"currentVersionId"`
	}
	if json.Unmarshal(b, &raw) == nil {
		e.State = raw.State
		// Zusatzfelder stehen laut Vertrag „im Body“ – je nach Server im error-Objekt oder daneben.
		e.Offset, e.ExistingID, e.CurrentVersionID = raw.Offset, raw.ExistingID, raw.CurrentVersionID
		if raw.Error != nil {
			e.Code, e.Message = raw.Error.Code, raw.Error.Message
			if raw.Error.Offset != nil {
				e.Offset = raw.Error.Offset
			}
			if raw.Error.ExistingID != "" {
				e.ExistingID = raw.Error.ExistingID
			}
			if raw.Error.CurrentVersionID != "" {
				e.CurrentVersionID = raw.Error.CurrentVersionID
			}
		} else if raw.State != "" {
			e.Code = raw.State
		}
	}
	return e
}

func pathEscape(s string) string { return url.PathEscape(s) }
