// Hilfsprogramm für scripts/third-party-notices/generate.py: erkennt die Lizenz(en) in Lizenzdateien
// (SPDX-Kennungen über github.com/google/licensecheck). Ausgabe je Datei: Pfad<TAB>Abdeckung<TAB>Kennungen.
package main

import (
	"fmt"
	"os"
	"strings"

	"github.com/google/licensecheck"
)

func main() {
	for _, f := range os.Args[1:] {
		b, err := os.ReadFile(f)
		if err != nil {
			fmt.Printf("%s\t0%%\t\n", f)
			continue
		}
		cov := licensecheck.Scan(b)
		var ids []string
		for _, m := range cov.Match {
			ids = append(ids, m.ID)
		}
		fmt.Printf("%s\t%.0f%%\t%s\n", f, cov.Percent, strings.Join(ids, ","))
	}
}
