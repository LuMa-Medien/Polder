package api

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"strconv"
	"strings"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/ratelimit"
)

// ProxyJobSettings ist settings.proxyJobs (docs/API.md „Vom PC erzeugte Abspielversionen“): 360°-Abspielversionen
// auf diesem PC erzeugen. Standard aus; OnlyOnAC fehlt = true.
type ProxyJobSettings struct {
	Enabled  bool    `json:"enabled"`
	Window   *Window `json:"window"`
	OnlyOnAC *bool   `json:"onlyOnAC,omitempty"`
}

// OnlyOnACOrDefault liefert onlyOnAC (Standard true).
func (p *ProxyJobSettings) OnlyOnACOrDefault() bool {
	return p == nil || p.OnlyOnAC == nil || *p.OnlyOnAC
}

// ProxyJob ist ein vom Server vergebener Auftrag (GET /devices/self/proxy-jobs).
type ProxyJob struct {
	JobID            string         `json:"jobId"`
	Target           string         `json:"target"` // file | media
	ID               string         `json:"id"`
	VersionID        *string        `json:"versionId"`
	Size             int64          `json:"size"`
	Name             string         `json:"name"`
	Projection       string         `json:"projection"`
	ProjectionParams map[string]any `json:"projectionParams"`
	VideoCodec       string         `json:"videoCodec"`
	DurationMs       *int64         `json:"durationMs"`
}

// Layout liefert projectionParams.layout ("" = keins).
func (j ProxyJob) Layout() string {
	s, _ := j.ProjectionParams["layout"].(string)
	return s
}

// OriginalPath ist der Pfad zum Original des Auftrags (Range, für Agent-Token im Rahmen des Jobs erlaubt).
func (j ProxyJob) OriginalPath() string {
	if j.Target == "media" {
		return "/media/" + pathEscape(j.ID) + "/original"
	}
	p := "/files/nodes/" + pathEscape(j.ID) + "/content"
	if j.VersionID != nil && *j.VersionID != "" {
		p += "?version=" + url.QueryEscape(*j.VersionID)
	}
	return p
}

// ProxyUploadRequest ist der Body von POST /devices/self/proxy-jobs/{jobId}/upload.
type ProxyUploadRequest struct {
	SHA256           string         `json:"sha256"`
	Size             int64          `json:"size"`
	Width            int            `json:"width"`
	Height           int            `json:"height"`
	VideoCodec       string         `json:"videoCodec"`
	DurationMs       int64          `json:"durationMs"`
	Projection       string         `json:"projection"`
	ProjectionParams map[string]any `json:"projectionParams"`
}

// UploadStart ist die Antwort beim Anlegen eines Uploads.
type UploadStart struct {
	UploadID  string    `json:"uploadId"`
	Offset    int64     `json:"offset"`
	ChunkSize int64     `json:"chunkSize"`
	ExpiresAt time.Time `json:"expiresAt"`
}

func proxyJobPath(jobID, action string) string {
	return "/devices/self/proxy-jobs/" + pathEscape(jobID) + "/" + action
}

// ProxyJobs holt den nächsten Auftrag (höchstens einer je Gerät, Vergabe mit 6 h Lease).
func (c *Client) ProxyJobs(ctx context.Context) ([]ProxyJob, error) {
	var out struct {
		Jobs []ProxyJob `json:"jobs"`
	}
	_, err := c.do(ctx, http.MethodGet, "/devices/self/proxy-jobs?limit=1", nil, &out)
	return out.Jobs, err
}

// ProxyJobHeartbeat verlängert die Lease.
func (c *Client) ProxyJobHeartbeat(ctx context.Context, jobID string) error {
	_, err := c.do(ctx, http.MethodPost, proxyJobPath(jobID, "heartbeat"), map[string]any{}, nil)
	return err
}

// ProxyJobRelease gibt den Auftrag frei (später erneut, auch an andere Geräte).
func (c *Client) ProxyJobRelease(ctx context.Context, jobID string) error {
	_, err := c.do(ctx, http.MethodPost, proxyJobPath(jobID, "release"), map[string]any{}, nil)
	return err
}

// ProxyJobFail meldet einen Fehlschlag (nach 3 Fehlschlägen bietet der Server das Video nicht mehr an).
func (c *Client) ProxyJobFail(ctx context.Context, jobID, msg string) error {
	_, err := c.do(ctx, http.MethodPost, proxyJobPath(jobID, "fail"), map[string]any{"error": msg}, nil)
	return err
}

// StartProxyUpload legt den Upload der erzeugten Abspielversion an.
func (c *Client) StartProxyUpload(ctx context.Context, jobID string, req ProxyUploadRequest) (*UploadStart, error) {
	var out UploadStart
	if _, err := c.do(ctx, http.MethodPost, proxyJobPath(jobID, "upload"), req, &out); err != nil {
		return nil, err
	}
	if out.UploadID == "" {
		return nil, errors.New("Antwort ohne uploadId")
	}
	return &out, nil
}

// CompleteUpload schließt einen Upload ab (POST /uploads/{id}/complete, Antwort wird nicht ausgewertet).
func (c *Client) CompleteUpload(ctx context.Context, uploadID string) error {
	ctx, cancel := context.WithTimeout(ctx, 15*time.Minute)
	defer cancel()
	_, err := c.do(ctx, http.MethodPost, "/uploads/"+pathEscape(uploadID)+"/complete", map[string]any{}, nil)
	return err
}

// RangeInfo beschreibt eine Antwort von DownloadRange.
type RangeInfo struct {
	// Resumed: der Server liefert ab dem gewünschten Offset (206); sonst die ganze Datei ab 0.
	Resumed bool
	// Total ist die Gesamtgröße (-1 = unbekannt), ETag ohne Anführungszeichen.
	Total int64
	ETag  string
}

// DownloadRange lädt path ab offset (Range, mit If-Range = etag, falls bekannt). open bekommt vor dem ersten
// Byte die Antwortdaten und liefert das Ziel: bei Resumed=false muss es von vorn beginnen. Liefert die Zahl
// der geschriebenen Bytes.
func (c *Client) DownloadRange(ctx context.Context, path string, offset int64, etag string,
	open func(RangeInfo) (io.Writer, error), lim *ratelimit.Limiter) (int64, error) {
	req, err := c.newRequest(ctx, http.MethodGet, path, nil)
	if err != nil {
		return 0, err
	}
	req.Header.Set("Accept", "*/*")
	if offset > 0 {
		req.Header.Set("Range", "bytes="+strconv.FormatInt(offset, 10)+"-")
		if etag != "" {
			req.Header.Set("If-Range", `"`+etag+`"`)
		}
	}
	resp, err := c.HTTP.Do(req)
	if err != nil {
		return 0, err
	}
	defer resp.Body.Close()
	info := RangeInfo{Total: -1, ETag: CleanETag(resp.Header.Get("ETag"))}
	switch resp.StatusCode {
	case http.StatusOK:
		info.Total = resp.ContentLength
	case http.StatusPartialContent:
		start, total, ok := parseContentRange(resp.Header.Get("Content-Range"))
		if !ok || start != offset {
			return 0, fmt.Errorf("Antwort mit unerwartetem Bereich %q", resp.Header.Get("Content-Range"))
		}
		info.Resumed, info.Total = true, total
	case http.StatusRequestedRangeNotSatisfiable:
		// schon vollständig (oder Datei kleiner geworden – das merkt der Aufrufer an Größe/Hash)
		_, total, _ := parseContentRange(resp.Header.Get("Content-Range"))
		info.Resumed, info.Total = true, total
		if _, err := open(info); err != nil {
			return 0, err
		}
		return 0, nil
	default:
		return 0, parseError(resp)
	}
	w, err := open(info)
	if err != nil {
		return 0, err
	}
	return io.Copy(w, lim.Reader(ctx, resp.Body))
}

// CleanETag entfernt W/ und Anführungszeichen.
func CleanETag(s string) string {
	s = strings.TrimPrefix(strings.TrimSpace(s), "W/")
	return strings.Trim(s, `"`)
}

// parseContentRange liest „bytes a-b/total“ bzw. „bytes */total“.
func parseContentRange(h string) (start, total int64, ok bool) {
	rest, found := strings.CutPrefix(strings.TrimSpace(h), "bytes ")
	if !found {
		return 0, -1, false
	}
	rng, tot, found := strings.Cut(rest, "/")
	if !found {
		return 0, -1, false
	}
	total = -1
	if tot != "*" {
		v, err := strconv.ParseInt(tot, 10, 64)
		if err != nil {
			return 0, -1, false
		}
		total = v
	}
	if rng == "*" {
		return 0, total, true
	}
	a, _, found := strings.Cut(rng, "-")
	v, err := strconv.ParseInt(a, 10, 64)
	if !found || err != nil {
		return 0, -1, false
	}
	return v, total, true
}

// MarshalProxyParams kopiert projectionParams (nil → leeres Objekt).
func MarshalProxyParams(p map[string]any) map[string]any {
	out := map[string]any{}
	if p == nil {
		return out
	}
	b, err := json.Marshal(p)
	if err != nil {
		return out
	}
	_ = json.Unmarshal(b, &out)
	return out
}
