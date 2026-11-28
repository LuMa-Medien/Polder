package links

import "testing"

func TestCheck(t *testing.T) {
	srv := "https://polder.example.org"
	ok := []string{
		"https://polder.example.org/#/geraete/abc",
		"https://POLDER.example.org/koppeln?code=X",
	}
	for _, u := range ok {
		if _, err := Check(u, srv); err != nil {
			t.Errorf("%s abgelehnt: %v", u, err)
		}
	}
	bad := []string{
		"http://polder.example.org/",
		"https://polder.example.org.evil.example/",
		"https://evil.example/",
		"https://user:pw@polder.example.org/",
		"file:///etc/passwd",
		"javascript:alert(1)",
		"ms-settings:privacy",
		"//polder.example.org/",
		"",
	}
	for _, u := range bad {
		if _, err := Check(u, srv); err == nil {
			t.Errorf("%q angenommen", u)
		}
	}
	if _, err := Check("http://127.0.0.1:8080/#/x", "http://127.0.0.1:8080"); err != nil {
		t.Errorf("lokaler Entwicklungsserver abgelehnt: %v", err)
	}
	if _, err := Check("https://neu.example/koppeln", srv, "https://neu.example"); err != nil {
		t.Errorf("Server der Kopplung abgelehnt: %v", err)
	}
}
