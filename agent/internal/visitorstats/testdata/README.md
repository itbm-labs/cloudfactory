# Test data of the visitor statistics

The tests of the country lookup (`geo_test.go`) use these two small MaxMind DB files. They have
no real data.

- `country.mmdb`: the database type `DBIP-Country-Lite`, with these networks:
  - `8.8.8.0/24`: `US`
  - `81.2.69.0/24`: `GB`
  - `2a02:8100::/32`: `DE`
  - `185.0.0.0/24`: `ZZ` (no country)
- `asn.mmdb`: the database type `GeoLite2-ASN`, with `8.8.8.0/24`. The agent must refuse it,
  because it is not a country database.

A throwaway program made the files with `github.com/maxmind/mmdbwriter` v1.2.0, in a temporary
module outside the repository. Thus the agent module does not have that dependency. To make the
files again, do these steps:

1. Make an empty directory outside the repository.
2. Put the program below in `main.go` in that directory.
3. Run `go mod init mkmmdb && go mod tidy` in that directory.
4. Run `go run . PATH/agent/internal/visitorstats/testdata`.

```go
// mkmmdb writes the small MaxMind DB files of the tests of agent/internal/visitorstats.
package main

import (
	"log"
	"net"
	"os"
	"path/filepath"

	"github.com/maxmind/mmdbwriter"
	"github.com/maxmind/mmdbwriter/mmdbtype"
)

func country(iso, name string) mmdbtype.Map {
	return mmdbtype.Map{
		"country": mmdbtype.Map{
			"iso_code": mmdbtype.String(iso),
			"names":    mmdbtype.Map{"en": mmdbtype.String(name)},
		},
	}
}

func write(path, kind string, records map[string]mmdbtype.DataType) {
	t, err := mmdbwriter.New(mmdbwriter.Options{
		DatabaseType: kind,
		Description:  map[string]string{"en": "Test data of the Cloudfactory agent. Not real data."},
		Languages:    []string{"en"},
		IPVersion:    6,
		RecordSize:   24,
	})
	if err != nil {
		log.Fatal(err)
	}
	for cidr, v := range records {
		_, n, err := net.ParseCIDR(cidr)
		if err != nil {
			log.Fatal(err)
		}
		if err := t.Insert(n, v); err != nil {
			log.Fatal(err)
		}
	}
	f, err := os.Create(path)
	if err != nil {
		log.Fatal(err)
	}
	if _, err := t.WriteTo(f); err != nil {
		log.Fatal(err)
	}
	if err := f.Close(); err != nil {
		log.Fatal(err)
	}
}

func main() {
	dir := os.Args[1]
	write(filepath.Join(dir, "country.mmdb"), "DBIP-Country-Lite", map[string]mmdbtype.DataType{
		"8.8.8.0/24":     country("US", "United States"),
		"81.2.69.0/24":   country("GB", "United Kingdom"),
		"2a02:8100::/32": country("DE", "Germany"),
		"185.0.0.0/24": mmdbtype.Map{"country": mmdbtype.Map{"iso_code": mmdbtype.String("ZZ")}},
	})
	write(filepath.Join(dir, "asn.mmdb"), "GeoLite2-ASN", map[string]mmdbtype.DataType{
		"8.8.8.0/24": mmdbtype.Map{"autonomous_system_number": mmdbtype.Uint32(15169), "autonomous_system_organization": mmdbtype.String("GOOGLE")},
	})
}
```
