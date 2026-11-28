// Package pairing koppelt den Agent mit einem Polder-Konto (Konzept 5.5): Code anfordern,
// anzeigen bzw. Link öffnen, alle 3 s nachfragen, Token speichern.
package pairing

import (
	"context"
	"errors"
	"sync"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/config"
	"github.com/LuMa-Medien/polder/client/internal/platform"
	"github.com/LuMa-Medien/polder/client/internal/version"
)

// PollInterval ist der Abstand der Nachfragen (Vertrag: 3 s).
var PollInterval = 3 * time.Second

// ErrExpired: Der Code ist abgelaufen (15 min).
var ErrExpired = errors.New("pairing code expired - please start again")

// Request baut die Kopplungsanfrage aus der Konfiguration.
func Request(c *config.Config, name, kind string) api.PairRequest {
	if name == "" {
		name = c.DeviceName
	}
	if name == "" {
		name = platform.Hostname()
	}
	if kind == "" {
		kind = platform.DefaultKind()
	}
	return api.PairRequest{
		Name: name, Platform: platform.Platform(), Kind: kind, Hostname: platform.Hostname(),
		OSVersion: platform.OSVersion(), AgentVersion: version.String(), InstallationID: c.InstallationID,
	}
}

// Wait fragt nach, bis die Kopplung bestätigt wurde, abläuft oder ctx endet.
// Vorübergehende Netzfehler werden ignoriert.
func Wait(ctx context.Context, client *api.Client, start *api.PairStart) (*api.PairPoll, error) {
	t := time.NewTicker(PollInterval)
	defer t.Stop()
	for {
		select {
		case <-ctx.Done():
			return nil, ctx.Err()
		case <-t.C:
		}
		res, err := client.PairPoll(ctx, start.PairingID, start.PollToken)
		if err != nil {
			if ctx.Err() != nil {
				return nil, ctx.Err()
			}
			if api.IsTemporary(err) {
				continue
			}
			return nil, err
		}
		switch res.State {
		case "approved":
			if res.Token == "" {
				return nil, errors.New("server did not deliver a token")
			}
			return res, nil
		case "expired":
			return nil, ErrExpired
		}
		if !start.ExpiresAt.IsZero() && time.Now().After(start.ExpiresAt.Add(30*time.Second)) {
			return nil, ErrExpired
		}
	}
}

// Save speichert Token und Gerätedaten nach erfolgreicher Kopplung. kind (desktop|server) wird lokal
// festgehalten (config.DeviceKind). Die Freigaben der Sync-Ordner beginnen nur für ein anderes Gerät (andere
// Geräte-ID oder anderer Server) leer; koppelt sich dasselbe Gerät neu (der Server übernimmt ein Gerät derselben
// Installation), bleiben sie erhalten.
func Save(store *config.Store, serverURL, name, kind string, res *api.PairPoll) error {
	if kind != config.KindDesktop && kind != config.KindServer {
		return errors.New("device type must be desktop or server")
	}
	prev, err := store.Load()
	if err != nil {
		return err
	}
	ap, exists, err := store.LoadSyncApprovals()
	same := err == nil && exists && prev.DeviceID != "" && prev.DeviceID == res.DeviceID && ap.DeviceID == res.DeviceID &&
		prev.ServerURL == serverURL
	if !same {
		if err := store.ResetSyncApprovals(res.DeviceID); err != nil {
			return err
		}
	}
	if err := store.SaveToken(res.Token); err != nil {
		return err
	}
	_, err = store.Update(func(c *config.Config) error {
		c.ServerURL = serverURL
		c.DeviceID = res.DeviceID
		c.DeviceKind = kind
		if name != "" {
			c.DeviceName = name
		}
		if res.User != nil {
			c.UserEmail = res.User.Email
		}
		now := time.Now().UTC()
		c.PairedAt = &now
		return nil
	})
	return err
}

// Session ist eine Kopplung im Hintergrund (lokale Schnittstelle der Desktop-Oberfläche).
type Session struct {
	mu        sync.Mutex
	state     string // none | pending | approved | expired | error
	code      string
	url       string
	expiresAt time.Time
	err       string
	cancel    context.CancelFunc
}

// SessionView ist der sichtbare Stand.
type SessionView struct {
	State     string     `json:"state"`
	Code      string     `json:"code,omitempty"`
	URL       string     `json:"url,omitempty"`
	ExpiresAt *time.Time `json:"expiresAt,omitempty"`
	Error     string     `json:"error,omitempty"`
}

// View liefert den Stand.
func (s *Session) View() SessionView {
	s.mu.Lock()
	defer s.mu.Unlock()
	v := SessionView{State: s.state, Code: s.code, URL: s.url, Error: s.err}
	if v.State == "" {
		v.State = "none"
	}
	if !s.expiresAt.IsZero() {
		t := s.expiresAt
		v.ExpiresAt = &t
	}
	return v
}

// Start beginnt eine Kopplung; onApproved wird nach Bestätigung aufgerufen (Token speichern).
func (s *Session) Start(ctx context.Context, client *api.Client, req api.PairRequest,
	onApproved func(*api.PairPoll) error) (SessionView, error) {
	s.Cancel()
	start, err := client.Pair(ctx, req)
	if err != nil {
		return SessionView{}, err
	}
	pctx, cancel := context.WithDeadline(context.WithoutCancel(ctx), start.ExpiresAt.Add(time.Minute))
	s.mu.Lock()
	s.state, s.code, s.url, s.expiresAt, s.err, s.cancel = "pending", start.Code, start.URL, start.ExpiresAt, "", cancel
	s.mu.Unlock()
	go func() {
		defer cancel()
		res, err := Wait(pctx, client, start)
		if err == nil {
			err = onApproved(res)
		}
		s.mu.Lock()
		defer s.mu.Unlock()
		if s.code != start.Code {
			return // inzwischen neu gestartet
		}
		switch {
		case err == nil:
			s.state = "approved"
		case errors.Is(err, ErrExpired), errors.Is(err, context.DeadlineExceeded):
			s.state = "expired"
		case errors.Is(err, context.Canceled):
			s.state = "none"
		default:
			s.state, s.err = "error", err.Error()
		}
	}()
	return s.View(), nil
}

// Cancel bricht eine laufende Kopplung ab.
func (s *Session) Cancel() {
	s.mu.Lock()
	c := s.cancel
	s.cancel = nil
	if s.state == "pending" {
		s.state = "none"
	}
	s.mu.Unlock()
	if c != nil {
		c()
	}
}
