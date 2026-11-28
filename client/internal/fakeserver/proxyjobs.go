package fakeserver

import (
	"bytes"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"net/http"
	"strconv"
	"time"
)

// ProxyJob ist ein Auftrag für eine vom PC erzeugte 360°-Abspielversion (docs/API.md „Vom PC erzeugte
// Abspielversionen“). Tests lesen/ändern die Felder unter Mu.
type ProxyJob struct {
	JobID            string
	Target           string // file | media
	ID               string
	VersionID        *string
	Name             string
	Projection       string
	ProjectionParams map[string]any
	VideoCodec       string
	DurationMs       *int64

	// State: open | leased | done | failed
	State      string
	Fails      int
	Errors     []string
	Heartbeats int
	Releases   int
	LeasedAt   time.Time
	// Result: Angaben des Uploads und die hochgeladenen Daten nach complete
	Result     map[string]any
	ResultData []byte
}

// proxyUpload verbindet einen Upload mit seinem Auftrag.
type proxyUpload struct {
	JobID string
	Meta  map[string]any
}

// AddProxyJob legt einen offenen Auftrag für ein Original an (content: Inhalt des Originals). target "media"
// legt ein Medium an, sonst eine Datei im Wurzelordner.
func (s *Server) AddProxyJob(target, name, projection string, params map[string]any, content []byte) *ProxyJob {
	s.Mu.Lock()
	defer s.Mu.Unlock()
	sum := sha256.Sum256(content)
	sha := hex.EncodeToString(sum[:])
	s.contents[sha] = content
	j := &ProxyJob{JobID: s.newID(), Target: target, Name: name, Projection: projection, ProjectionParams: params,
		VideoCodec: "hevc", State: "open"}
	if target == "media" {
		if s.Media == nil {
			s.Media = map[string]string{}
		}
		j.ID = s.newID()
		s.Media[j.ID] = sha
	} else {
		now := time.Now().UTC()
		n := &node{ID: s.newID(), Kind: "file", Name: name, VersionID: s.newID(), SHA: sha, Size: int64(len(content)),
			ModifiedAt: now, CreatedAt: now, UpdatedAt: now, Origin: "web"}
		s.nodes[n.ID] = n
		j.ID = n.ID
		v := n.VersionID
		j.VersionID = &v
	}
	s.ProxyJobsList = append(s.ProxyJobsList, j)
	return j
}

func (s *Server) proxyJob(id string) *ProxyJob {
	for _, j := range s.ProxyJobsList {
		if j.JobID == id {
			return j
		}
	}
	return nil
}

func (s *Server) originalSize(j *ProxyJob) int64 {
	if j.Target == "media" {
		return int64(len(s.contents[s.Media[j.ID]]))
	}
	if n := s.nodes[j.ID]; n != nil {
		return n.Size
	}
	return 0
}

func (s *Server) proxyJobJSON(j *ProxyJob) map[string]any {
	return map[string]any{"jobId": j.JobID, "target": j.Target, "id": j.ID, "versionId": j.VersionID,
		"size": s.originalSize(j), "name": j.Name, "projection": j.Projection, "projectionParams": j.ProjectionParams,
		"videoCodec": j.VideoCodec, "durationMs": j.DurationMs}
}

// proxyJobs bedient /devices/self/proxy-jobs… (true = Pfad gehört dazu).
func (s *Server) proxyJobs(w http.ResponseWriter, r *http.Request, m string, parts []string) bool {
	if len(parts) < 3 || parts[0] != "devices" || parts[1] != "self" || parts[2] != "proxy-jobs" {
		return false
	}
	if s.ProxyJobsMissing {
		writeErr(w, 404, "not_found", "unbekannter Pfad", nil)
		return true
	}
	switch {
	case m == "GET" && len(parts) == 3:
		jobs := []any{}
		// ein Job je Gerät: zuerst der schon vergebene, sonst den nächsten offenen
		var pick *ProxyJob
		for _, j := range s.ProxyJobsList {
			if j.State == "leased" {
				pick = j
				break
			}
		}
		if pick == nil {
			for _, j := range s.ProxyJobsList {
				if j.State == "open" && j.Fails < 3 {
					pick = j
					break
				}
			}
		}
		if pick != nil {
			pick.State, pick.LeasedAt = "leased", time.Now()
			jobs = append(jobs, s.proxyJobJSON(pick))
		}
		writeJSON(w, 200, map[string]any{"jobs": jobs})
	case m == "POST" && len(parts) == 5:
		j := s.proxyJob(parts[3])
		if j == nil || j.State != "leased" {
			writeErr(w, 404, "not_found", "Auftrag nicht gefunden", nil)
			return true
		}
		switch parts[4] {
		case "heartbeat":
			j.Heartbeats++
			w.WriteHeader(204)
		case "release":
			j.Releases++
			j.State = "open"
			w.WriteHeader(204)
		case "fail":
			var body struct {
				Error string `json:"error"`
			}
			_ = json.NewDecoder(r.Body).Decode(&body)
			j.Fails++
			j.Errors = append(j.Errors, body.Error)
			j.State = "open"
			if j.Fails >= 3 {
				j.State = "failed"
			}
			w.WriteHeader(204)
		case "upload":
			if s.ProxyUploadUnavailable > 0 {
				s.ProxyUploadUnavailable--
				w.Header().Set("Retry-After", "1")
				writeErr(w, 503, "storage_unavailable", "Storage Box nicht erreichbar", nil)
				return true
			}
			var meta map[string]any
			if err := json.NewDecoder(r.Body).Decode(&meta); err != nil {
				writeErr(w, 400, "bad_request", "Ungültiges JSON", nil)
				return true
			}
			sha, _ := meta["sha256"].(string)
			size, _ := meta["size"].(float64)
			if len(sha) != 64 || size <= 0 || meta["width"] == nil || meta["height"] == nil || meta["projection"] == nil {
				writeErr(w, 422, "validation_failed", "ungültig", nil)
				return true
			}
			// offenen Upload desselben Auftrags fortsetzen
			for _, u := range s.uploads {
				if u.Proxy != nil && u.Proxy.JobID == j.JobID && u.Req.SHA256 == sha {
					writeJSON(w, 201, map[string]any{"uploadId": u.ID, "offset": len(u.Data), "chunkSize": s.ChunkSize,
						"expiresAt": time.Now().Add(7 * 24 * time.Hour).UTC()})
					return true
				}
			}
			u := &upload{ID: s.newID(), Req: uploadReq{SHA256: sha, Size: int64(size)}, Proxy: &proxyUpload{JobID: j.JobID, Meta: meta}}
			s.uploads[u.ID] = u
			writeJSON(w, 201, map[string]any{"uploadId": u.ID, "offset": 0, "chunkSize": s.ChunkSize,
				"expiresAt": time.Now().Add(7 * 24 * time.Hour).UTC()})
		default:
			writeErr(w, 404, "not_found", "unbekannter Pfad", nil)
		}
	default:
		writeErr(w, 404, "not_found", "unbekannter Pfad", nil)
	}
	return true
}

// completeProxy schließt den Upload einer Abspielversion ab.
func (s *Server) completeProxy(w http.ResponseWriter, u *upload) {
	j := s.proxyJob(u.Proxy.JobID)
	if j == nil || j.State != "leased" {
		writeErr(w, 404, "not_found", "Auftrag nicht gefunden", nil)
		return
	}
	j.State, j.Result, j.ResultData = "done", u.Proxy.Meta, u.Data
	delete(s.uploads, u.ID)
	writeJSON(w, 201, map[string]any{"playback": map[string]any{"source": "generated", "id": s.newID()}})
}

// serveOriginal liefert Inhalt mit Range/If-Range (wie /files/nodes/{id}/content bzw. /media/{id}/original).
// DownloadCut > 0 bricht die nächste Antwort nach so vielen Bytes ab (einmalig, für Fortsetzen-Tests).
func (s *Server) serveOriginal(w http.ResponseWriter, r *http.Request, sha string) {
	data, ok := s.contents[sha]
	if !ok {
		writeErr(w, 404, "not_found", "nicht gefunden", nil)
		return
	}
	s.OriginalRequests = append(s.OriginalRequests, r.Header.Get("Range"))
	w.Header().Set("ETag", `"`+sha+`"`)
	w.Header().Set("Content-Type", "application/octet-stream")
	if cut := s.DownloadCut; cut > 0 && r.Header.Get("Range") == "" && cut < int64(len(data)) {
		s.DownloadCut = 0
		w.Header().Set("Content-Length", strconv.Itoa(len(data)))
		w.WriteHeader(200)
		_, _ = w.Write(data[:cut])
		if f, ok := w.(http.Flusher); ok {
			f.Flush()
		}
		panic(http.ErrAbortHandler)
	}
	http.ServeContent(w, r, "", time.Time{}, bytes.NewReader(data))
}
