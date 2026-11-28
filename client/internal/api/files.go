package api

import (
	"context"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"strconv"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/ratelimit"
)

// FileNode laut API („Dateien“).
type FileNode struct {
	ID         string     `json:"id"`
	ParentID   string     `json:"parentId"` // "" = Wurzel des Eigentümers
	Kind       string     `json:"kind"`     // file | folder
	Name       string     `json:"name"`
	Size       int64      `json:"size"`
	MimeType   string     `json:"mimeType"`
	SHA256     string     `json:"sha256"`
	VersionID  string     `json:"versionId"`
	ModifiedAt time.Time  `json:"modifiedAt"`
	CreatedAt  time.Time  `json:"createdAt"`
	UpdatedAt  time.Time  `json:"updatedAt"`
	Origin     string     `json:"origin"`
	Role       string     `json:"role"`
	TrashedAt  *time.Time `json:"trashedAt"`
}

// IsFolder meldet Ordner.
func (n FileNode) IsFolder() bool { return n.Kind == "folder" }

// PathItem ist ein Element der Pfadleiste.
type PathItem struct {
	ID   string `json:"id"`
	Name string `json:"name"`
}

// Children ist eine Seite von GET /files/folders/{id}/children.
type Children struct {
	Folder     *FileNode  `json:"folder"`
	Path       []PathItem `json:"path"`
	Items      []FileNode `json:"items"`
	NextCursor string     `json:"nextCursor"`
}

// Changes ist eine Seite von GET /files/changes.
type Changes struct {
	Cursor  string     `json:"cursor"`
	HasMore bool       `json:"hasMore"`
	Nodes   []FileNode `json:"nodes"`
	Deleted []string   `json:"deleted"`
}

// FileUploadRequest ist der Body von POST /files/uploads.
type FileUploadRequest struct {
	SHA256        string    `json:"sha256"`
	Size          int64     `json:"size"`
	ParentID      *string   `json:"parentId"`
	Name          string    `json:"name"`
	ModifiedAt    time.Time `json:"modifiedAt"`
	MimeType      string    `json:"mimeType,omitempty"`
	OnConflict    string    `json:"onConflict,omitempty"` // version | rename | fail
	BaseVersionID *string   `json:"baseVersionId"`
	Origin        string    `json:"origin,omitempty"`
	DeviceName    string    `json:"deviceName,omitempty"`
}

// fileUploadStart ist die Antwort auf POST /files/uploads.
type fileUploadStart struct {
	Status    string    `json:"status"` // exists | upload
	File      *FileNode `json:"file"`
	UploadID  string    `json:"uploadId"`
	Offset    int64     `json:"offset"`
	ChunkSize int64     `json:"chunkSize"`
}

// DefaultChunkSize ist die Stückgröße für PATCH /uploads/{id} (8 MiB, Vertrag).
const DefaultChunkSize = 8 << 20

// FolderID wandelt "" in „root“ für Pfade.
func folderRef(id string) string {
	if id == "" {
		return "root"
	}
	return pathEscape(id)
}

// Children listet eine Seite eines Ordners ("" = eigene Wurzel).
func (c *Client) Children(ctx context.Context, folderID, cursor string) (*Children, error) {
	q := url.Values{"limit": {"200"}}
	if cursor != "" {
		q.Set("cursor", cursor)
	}
	var out Children
	_, err := c.do(ctx, http.MethodGet, "/files/folders/"+folderRef(folderID)+"/children?"+q.Encode(), nil, &out)
	return &out, err
}

// AllChildren listet einen Ordner vollständig.
func (c *Client) AllChildren(ctx context.Context, folderID string) ([]FileNode, *Children, error) {
	var all []FileNode
	var first *Children
	cursor := ""
	for {
		page, err := c.Children(ctx, folderID, cursor)
		if err != nil {
			return nil, nil, err
		}
		if first == nil {
			first = page
		}
		all = append(all, page.Items...)
		if page.NextCursor == "" {
			return all, first, nil
		}
		cursor = page.NextCursor
	}
}

// Node holt einen Knoten.
func (c *Client) Node(ctx context.Context, id string) (*FileNode, error) {
	var out FileNode
	_, err := c.do(ctx, http.MethodGet, "/files/nodes/"+pathEscape(id), nil, &out)
	return &out, err
}

// CreateFolder legt einen Ordner an; onConflict reuse liefert einen vorhandenen.
func (c *Client) CreateFolder(ctx context.Context, parentID, name, onConflict string) (*FileNode, error) {
	var parent *string
	if parentID != "" {
		parent = &parentID
	}
	var out FileNode
	_, err := c.do(ctx, http.MethodPost, "/files/folders",
		map[string]any{"parentId": parent, "name": name, "onConflict": onConflict}, &out)
	return &out, err
}

// EnsureFolder legt einen Pfad unterhalb von parentID an („A/B/C“).
func (c *Client) EnsureFolder(ctx context.Context, parentID, path string) (*FileNode, error) {
	var parent *string
	if parentID != "" {
		parent = &parentID
	}
	var out FileNode
	_, err := c.do(ctx, http.MethodPost, "/files/folders/ensure",
		map[string]any{"parentId": parent, "path": path}, &out)
	return &out, err
}

// DeleteNode verschiebt einen Knoten in den Papierkorb.
func (c *Client) DeleteNode(ctx context.Context, id string) (*FileNode, error) {
	var out FileNode
	_, err := c.do(ctx, http.MethodDelete, "/files/nodes/"+pathEscape(id), nil, &out)
	return &out, err
}

// FileChanges holt eine Seite des Änderungsprotokolls. Ohne Cursor liefert der Server den
// aktuellen Cursor und eine leere Liste.
func (c *Client) FileChanges(ctx context.Context, cursor string) (*Changes, error) {
	q := url.Values{"limit": {"500"}}
	if cursor != "" {
		q.Set("cursor", cursor)
	}
	var out Changes
	_, err := c.do(ctx, http.MethodGet, "/files/changes?"+q.Encode(), nil, &out)
	return &out, err
}

// DownloadContent schreibt den Inhalt eines Knotens (bestimmte Version, "" = aktuelle) nach w.
func (c *Client) DownloadContent(ctx context.Context, id, versionID string, w io.Writer, lim *ratelimit.Limiter) (int64, error) {
	p := "/files/nodes/" + pathEscape(id) + "/content"
	if versionID != "" {
		p += "?version=" + url.QueryEscape(versionID)
	}
	req, err := c.newRequest(ctx, http.MethodGet, p, nil)
	if err != nil {
		return 0, err
	}
	req.Header.Set("Accept", "*/*")
	resp, err := c.HTTP.Do(req)
	if err != nil {
		return 0, err
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return 0, parseError(resp)
	}
	return io.Copy(w, lim.Reader(ctx, resp.Body))
}

// UploadFile lädt eine Datei hoch: POST /files/uploads, dann PATCH-Stücke (8 MiB) ab dem
// Server-Offset, dann complete. offset_mismatch setzt beim gemeldeten Offset fort; ein
// Verbindungsfehler fragt den Offset per HEAD ab und versucht es bis zu fünfmal erneut.
// progress (optional) bekommt den aktuellen Offset.
func (c *Client) UploadFile(ctx context.Context, req FileUploadRequest, src io.ReaderAt,
	lim *ratelimit.Limiter, progress func(done int64)) (*FileNode, error) {
	var start fileUploadStart
	if _, err := c.do(ctx, http.MethodPost, "/files/uploads", req, &start); err != nil {
		return nil, err
	}
	if start.Status == "exists" {
		if start.File == nil {
			return nil, errors.New("Antwort ohne Datei")
		}
		if progress != nil {
			progress(req.Size)
		}
		return start.File, nil
	}
	if start.UploadID == "" {
		return nil, fmt.Errorf("unerwartete Antwort (status %q)", start.Status)
	}
	if err := c.SendChunks(ctx, start.UploadID, start.Offset, start.ChunkSize, req.Size, src, lim, progress); err != nil {
		return nil, err
	}
	var done struct {
		File FileNode `json:"file"`
	}
	ctx2, cancel := context.WithTimeout(ctx, 15*time.Minute)
	defer cancel()
	if _, err := c.do(ctx2, http.MethodPost, "/uploads/"+pathEscape(start.UploadID)+"/complete", map[string]any{}, &done); err != nil {
		return nil, err
	}
	return &done.File, nil
}

// SendChunks überträgt die Daten eines Uploads ab offset.
func (c *Client) SendChunks(ctx context.Context, uploadID string, offset, chunk, size int64, src io.ReaderAt,
	lim *ratelimit.Limiter, progress func(int64)) error {
	if chunk <= 0 || chunk > DefaultChunkSize {
		chunk = DefaultChunkSize
	}
	failures := 0
	for offset < size {
		n := min(chunk, size-offset)
		next, err := c.patchChunk(ctx, uploadID, offset, io.NewSectionReader(src, offset, n), n, lim)
		if err == nil {
			failures = 0
			offset = next
			if progress != nil {
				progress(offset)
			}
			continue
		}
		if e, ok := AsError(err); ok && e.Code == "offset_mismatch" && e.Offset != nil {
			offset = *e.Offset
			continue
		}
		if ctx.Err() != nil || !IsTemporary(err) {
			return err
		}
		failures++
		if failures > 5 {
			return err
		}
		// Wartezeit des Servers (503 storage_unavailable, z. B. Storage Box weg bei sehr großen Dateien; 429) gilt,
		// höchstens 60 s; danach Stand per HEAD holen – er kann auch kleiner sein als zuletzt gesendet
		wait := time.Duration(failures*failures) * time.Second
		if e, ok := AsError(err); ok && e.RetryAfter > wait {
			wait = min(e.RetryAfter, 60*time.Second)
		}
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-time.After(wait):
		}
		if off, herr := c.UploadOffset(ctx, uploadID); herr == nil {
			offset = off
		}
	}
	return nil
}

func (c *Client) patchChunk(ctx context.Context, uploadID string, offset int64, body io.Reader, n int64,
	lim *ratelimit.Limiter) (int64, error) {
	ctx, cancel := context.WithTimeout(ctx, 10*time.Minute)
	defer cancel()
	req, err := c.newRequest(ctx, http.MethodPatch, "/uploads/"+pathEscape(uploadID), lim.Reader(ctx, body))
	if err != nil {
		return 0, err
	}
	req.ContentLength = n
	req.Header.Set("Upload-Offset", strconv.FormatInt(offset, 10))
	req.Header.Set("Content-Type", "application/offset+octet-stream")
	resp, err := c.HTTP.Do(req)
	if err != nil {
		return 0, err
	}
	defer resp.Body.Close()
	if resp.StatusCode >= 400 {
		return 0, parseError(resp)
	}
	_, _ = io.Copy(io.Discard, io.LimitReader(resp.Body, 1<<16))
	if h := resp.Header.Get("Upload-Offset"); h != "" {
		if v, err := strconv.ParseInt(h, 10, 64); err == nil {
			return v, nil
		}
	}
	return offset + n, nil
}

// UploadOffset fragt den Server-Stand eines Uploads ab (HEAD /uploads/{id}).
func (c *Client) UploadOffset(ctx context.Context, uploadID string) (int64, error) {
	ctx, cancel := context.WithTimeout(ctx, time.Minute)
	defer cancel()
	req, err := c.newRequest(ctx, http.MethodHead, "/uploads/"+pathEscape(uploadID), nil)
	if err != nil {
		return 0, err
	}
	resp, err := c.HTTP.Do(req)
	if err != nil {
		return 0, err
	}
	defer resp.Body.Close()
	if resp.StatusCode >= 400 {
		return 0, &Error{Status: resp.StatusCode, Code: "http_" + strconv.Itoa(resp.StatusCode)}
	}
	return strconv.ParseInt(resp.Header.Get("Upload-Offset"), 10, 64)
}
