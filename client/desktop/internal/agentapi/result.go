package agentapi

import (
	"context"
	"encoding/json"
	"errors"
	"strings"
)

// Unavailable beschreibt, warum der Dienst nicht nutzbar ist (Daten für die Fehlerseite der Oberfläche).
type Unavailable struct {
	Kind      string `json:"kind"`      // no_token | token_denied | unreachable | rejected | other
	Message   string `json:"message"`   // deutsche Kurzfassung
	Detail    string `json:"detail"`    // technische Angabe
	TokenPath string `json:"tokenPath"` // erwarteter Ort der Token-Datei
	Addr      string `json:"addr"`      // Adresse der lokalen Schnittstelle
}

// Describe wandelt einen Fehler von Do in die Angaben für die Fehlerseite um.
func (c *Client) Describe(err error) *Unavailable {
	u := &Unavailable{Kind: "other", Message: err.Error(), Detail: err.Error(), TokenPath: c.loc.TokenPath(), Addr: c.loc.Addr()}
	var ue *UnavailableError
	if errors.As(err, &ue) {
		u.Kind, u.Message, u.Detail = ue.Kind, ue.Error(), ue.Detail
	}
	return u
}

// Result ist die Antwort, die die Webansicht von App.Call bekommt: Fehler des Dienstes (HTTP ≥ 400) stehen
// in Status/Code/Message, ein nicht erreichbarer Dienst in Unavailable. Es gibt bewusst keine
// JavaScript-Ausnahmen für erwartbare Zustände.
type Result struct {
	Status      int             `json:"status"`
	Data        json.RawMessage `json:"data"`
	Code        string          `json:"code"`
	Message     string          `json:"message"`
	RetryAfter  int             `json:"retryAfter"`
	Unavailable *Unavailable    `json:"unavailable"`
}

// Call ruft einen Endpunkt auf und liefert das Ergebnis in der Form für die Webansicht. Ungültige Aufrufe
// (Methode, Pfad) ergeben Status 400 „bad_request“, ohne dass etwas gesendet wird.
func (c *Client) Call(ctx context.Context, method, path, body string) Result {
	rep, err := c.Do(ctx, strings.ToUpper(method), path, json.RawMessage(body))
	if err != nil {
		var ue *UnavailableError
		if errors.As(err, &ue) {
			return Result{Unavailable: c.Describe(err)}
		}
		if errors.Is(err, ErrTimeout) || errors.Is(err, context.Canceled) {
			return Result{Status: 504, Code: "timeout", Message: ErrTimeout.Error()}
		}
		return Result{Status: 400, Code: "bad_request", Message: err.Error()}
	}
	return Result{Status: rep.Status, Data: rep.Data, Code: rep.Code, Message: rep.Message, RetryAfter: rep.RetryAfter}
}
