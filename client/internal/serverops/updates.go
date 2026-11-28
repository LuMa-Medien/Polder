package serverops

import (
	"context"
	"regexp"
	"sort"
	"strings"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/databases"
)

// collectUpdates zählt die ausstehenden Paket-Updates aus „apt list --upgradable“ (liest nur die vorhandenen
// Paketlisten; „apt update“ führt der Agent nie aus). Sicherheitsupdates stammen aus einer Suite „…-security“.
// Ohne apt: nil.
//
// aptReadOnly: Als root schriebe apt sonst bei veralteten Listen seine Zwischenspeicher pkgcache.bin und
// srcpkgcache.bin unter /var/cache/apt neu – leer gesetzt baut apt sie nur im Speicher (wie in Container-Abbildern).
var aptReadOnly = []string{"-o", "Dir::Cache::pkgcache=", "-o", "Dir::Cache::srcpkgcache="}

// Die Details (je Paket installierte und neue Version, Suite als origin) stammen aus derselben Ausgabe.
func collectUpdates(ctx context.Context, ex databases.Exec, now time.Time) (*api.UpdatesReport, []api.UpdateDetail, error) {
	if ex == nil {
		return nil, nil, nil
	}
	if _, err := ex.LookPath("apt"); err != nil {
		return nil, nil, nil
	}
	out, err := run(ctx, ex, append([]string{"apt", "list", "--upgradable"}, aptReadOnly...)...)
	if err != nil {
		return nil, nil, err
	}
	pending, security := parseAptUpgradable(out)
	return &api.UpdatesReport{Pending: pending, Security: security, CheckedAt: now.UTC().Truncate(time.Second)},
		parseAptDetails(out), nil
}

// parseAptUpgradable: „paket/trixie-security,trixie 1.2-3 amd64 [upgradable from: 1.2-2]“.
func parseAptUpgradable(out string) (pending, security int) {
	for _, line := range strings.Split(out, "\n") {
		if _, sec, ok := aptLine(line); ok {
			pending++
			if sec != "" {
				security++
			}
		}
	}
	return pending, security
}

// aptLine zerlegt eine Zeile von „apt list --upgradable“; sec = die Sicherheits-Suite (sonst "").
func aptLine(line string) (f []string, sec string, ok bool) {
	if !strings.Contains(line, "[upgradable from:") {
		return nil, "", false
	}
	f = strings.Fields(line)
	_, suites, ok := strings.Cut(f[0], "/")
	if !ok {
		return nil, "", false
	}
	for _, s := range strings.Split(suites, ",") {
		if strings.HasSuffix(s, "-security") || s == "security" {
			return f, s, true
		}
	}
	return f, "", true
}

var (
	debPackageRe = regexp.MustCompile(`^[a-z0-9][a-z0-9+.-]{0,99}$`)
	debVersionRe = regexp.MustCompile(`^[A-Za-z0-9.+~:_-]{1,100}$`)
	aptSuiteRe   = regexp.MustCompile(`^[A-Za-z0-9._-]{1,100}$`)
	aptFromRe    = regexp.MustCompile(`\[upgradable from: ([^\]\s]+)\]`)
)

// parseAptDetails: ein Eintrag je Paket mit gültigem Namen und gültigen Versionen, Sicherheitsupdates zuerst,
// sonst nach Name; origin = Sicherheits-Suite bzw. erste Suite (z. B. „trixie-security“, „trixie-updates“).
func parseAptDetails(out string) []api.UpdateDetail {
	items := []api.UpdateDetail{}
	for _, line := range strings.Split(out, "\n") {
		f, sec, ok := aptLine(line)
		if !ok || len(f) < 2 {
			continue
		}
		name, suites, _ := strings.Cut(f[0], "/")
		m := aptFromRe.FindStringSubmatch(line)
		if m == nil || !debPackageRe.MatchString(name) || !debVersionRe.MatchString(f[1]) || !debVersionRe.MatchString(m[1]) {
			continue
		}
		origin := sec
		if origin == "" {
			origin, _, _ = strings.Cut(suites, ",")
		}
		if !aptSuiteRe.MatchString(origin) {
			origin = ""
		}
		items = append(items, api.UpdateDetail{Package: name, Installed: m[1], Candidate: f[1], Security: sec != "", Origin: origin})
	}
	sort.SliceStable(items, func(i, j int) bool {
		if items[i].Security != items[j].Security {
			return items[i].Security
		}
		return items[i].Package < items[j].Package
	})
	return items
}
