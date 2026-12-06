package packs

import (
	"encoding/json"
	"os"
	"slices"
	"strings"
	"testing"
)

// The example app pack of the repository is an app pack with the defaults of cf-app/1.
func TestTheExampleAppPack(t *testing.T) {
	raw, err := os.ReadFile("../../../plugins/packs/example-app/pack.json")
	if err != nil {
		t.Fatal(err)
	}
	m, err := Parse(raw)
	if err != nil {
		t.Fatal(err)
	}
	if !m.IsApp() || m.IsDatabase() || m.PHP() || len(m.Images) != 0 {
		t.Fatalf("%+v", m)
	}
	a := m.App
	if a.Contract != AppContract || a.Version != "1.0.0" || a.PHP() || a.Start != "exec node server.js" {
		t.Errorf("%+v", a)
	}
	if len(a.Runtimes) != 1 || a.Runtimes[0].Runtime != "node" || !slices.Equal(a.Runtimes[0].Versions, []string{"24", "22"}) {
		t.Errorf("runtimes: %+v", a.Runtimes)
	}
	if len(a.Databases) != 2 || a.Databases[0].Engine != "postgresql" || a.Databases[1].Engine != EngineNone ||
		a.Databases[1].Environment["DATABASE_URL"] != "sqlite:data/app.db" {
		t.Errorf("databases %+v", a.Databases)
	}
	if !slices.Equal(a.Fields, []string{"adminEmail", "timezone"}) || !slices.Equal(a.Secrets, []string{"session"}) {
		t.Errorf("fields %v, secrets %v", a.Fields, a.Secrets)
	}
	// The defaults: the archive goes to /app, and a Node.js app has no document root.
	if len(a.Archives) != 1 || a.Archives[0].Path != "." || a.Archives[0].Strip != "1" || a.DocumentRoot != "" {
		t.Errorf("archives %+v, document root %q", a.Archives, a.DocumentRoot)
	}
	if a.AdminPath != "/admin/" || a.Health != "/health" || a.HealthContains != `"status":"ok"` || a.StartTimeout != "120" {
		t.Errorf("%+v", a)
	}
	if a.Environment["SESSION_SECRET"] != "{secret.session}" || !slices.Equal(a.Backup, []string{"node backup.js"}) {
		t.Errorf("%+v", a)
	}
}

// An app with no database, no paths and a PHP runtime gets the defaults of cf-app/1.
func TestTheDefaultsOfAnApp(t *testing.T) {
	m, err := Parse([]byte(`{"contract":"cf-pack/3","kind":"app","slug":"site","name":"Site","version":"1.0.0","publisher":"Example",
		"app":{"contract":"cf-app/1","version":"2.0","runtimes":[{"runtime":"apache-php-fpm","versions":["8.4"]}],
		"archives":[{"url":"https://example.com/site.zip","sha256":"` + strings.Repeat("a", 64) + `"}]}}`))
	if err != nil {
		t.Fatal(err)
	}
	a := m.App
	if !a.PHP() || a.DocumentRoot != "public" || a.AdminPath != "/" || a.Health != "/" || a.StartTimeout != "300" {
		t.Errorf("%+v", a)
	}
	if len(a.Databases) != 1 || a.Databases[0].Engine != EngineNone || a.Environment == nil {
		t.Errorf("databases %+v, environment %v", a.Databases, a.Environment)
	}
	if a.Archives[0].Path != "." || a.Archives[0].Strip != "0" {
		t.Errorf("%+v", a.Archives)
	}
}

// A JSON null is not a value. The agent refuses it in each key that the contract names, as the
// panel does, also in the keys of cf-pack/1. A key of the publisher can have null.
func TestAManifestRefusesNull(t *testing.T) {
	golang, err := os.ReadFile("../../../plugins/packs/golang/pack.json")
	if err != nil {
		t.Fatal(err)
	}
	for _, path := range [][]string{{"description"}, {"runtime", "defaultInstall"}, {"images", "supportEndsAt"}} {
		var m map[string]any
		if err := json.Unmarshal(golang, &m); err != nil {
			t.Fatal(err)
		}
		switch len(path) {
		case 1:
			m[path[0]] = nil
		default:
			parent := m[path[0]]
			if list, ok := parent.([]any); ok {
				parent = list[0]
			}
			parent.(map[string]any)[path[1]] = nil
		}
		raw, _ := json.Marshal(m)
		if _, err := Parse(raw); err == nil || !strings.Contains(err.Error(), "null") {
			t.Errorf("%v: %v", path, err)
		}
	}
	for _, app := range []string{
		`{"contract":"cf-app/1","version":null,"runtimes":[{"runtime":"node","versions":["24"]}],"start":"node a.js"}`,
		`{"contract":"cf-app/1","version":"1","runtimes":[{"runtime":"node","versions":[null]}],"start":"node a.js"}`,
		`{"contract":"cf-app/1","version":"1","runtimes":[{"runtime":"node","versions":["24"]}],"start":"node a.js","environment":{"A":null}}`,
		`{"contract":"cf-app/1","version":"1","runtimes":[{"runtime":"node","versions":["24"]}],"start":"node a.js","build":null}`,
		`{"contract":"cf-app/1","version":"1","runtimes":[{"runtime":"node","versions":["24"]}],"start":"node a.js","environment":null}`,
	} {
		raw := `{"contract":"cf-pack/3","kind":"app","slug":"site","name":"Site","version":"1.0.0","publisher":"Example","app":` + app + `}`
		if _, err := Parse([]byte(raw)); err == nil {
			t.Errorf("accepted: %s", app)
		}
	}
	ok := `{"contract":"cf-pack/3","kind":"app","slug":"site","name":"Site","version":"1.0.0","publisher":"Example","x-note":null,
		"app":{"contract":"cf-app/1","version":"1","runtimes":[{"runtime":"node","versions":["24"],"x-a":[null,{"b":null}]}],"start":"node a.js"}}`
	if _, err := Parse([]byte(ok)); err != nil {
		t.Errorf("a key of the publisher with null: %v", err)
	}
}

// The text of a manifest is UTF-8 with at most 16 levels, and a \u escape is not half of a
// surrogate pair. encoding/json would read these manifests. The panel refuses them.
func TestTheJSONOfAManifest(t *testing.T) {
	nest := func(n int) string { return strings.Repeat("[", n) + strings.Repeat("]", n) }
	for name, c := range map[string]struct {
		text string
		ok   bool
	}{
		"a pair":               {`"😀"`, true},
		"an escaped backslash": {`"\\ud800"`, true},
		"a high half":          {`"\ud800"`, false},
		"a low half":           {`"\udc00"`, false},
		"two high halves":      {`"\ud800𐀀"`, false},
		"a high half and text": {`"\ud800a"`, false},
		"not UTF-8":            {"\"\xff\"", false},
		"16 levels":            {nest(15), true},
		"17 levels":            {nest(16), false},
	} {
		raw := `{"contract":"cf-pack/1","kind":"runtime","slug":"golang","name":"Go","version":"1.0.0","publisher":"Example","x-a":` + c.text + `}`
		err := checkJSON([]byte(raw))
		if (err == nil) != c.ok {
			t.Errorf("%s: %v", name, err)
		}
	}
}
