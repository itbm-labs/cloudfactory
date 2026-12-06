package packs

import (
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"
)

// The app packs of Cloudfactory are the files plugins/packs/SLUG/pack.json with the publisher
// Cloudfactory and the kind app (docs/packs.md#the-packs-of-cloudfactory). An administrator
// installs them with no change, so each one must be correct here.
func TestTheAppPacksOfCloudfactory(t *testing.T) {
	paths, err := filepath.Glob("../../../plugins/packs/*/pack.json")
	if err != nil {
		t.Fatal(err)
	}
	found := 0
	for _, path := range paths {
		raw, err := os.ReadFile(path)
		if err != nil {
			t.Fatal(err)
		}
		m, err := Parse(raw)
		if err != nil {
			t.Errorf("%s: %v", path, err)
			continue
		}
		if m.Publisher != "Cloudfactory" || !m.IsApp() {
			continue
		}
		found++
		dir := filepath.Dir(path)
		a := m.App
		if m.Slug != filepath.Base(dir) {
			t.Errorf("%s: the slug %q is not the name of the directory", path, m.Slug)
		}
		if _, err := os.Stat(filepath.Join(dir, "README.md")); err != nil {
			t.Errorf("%s: %v", path, err)
		}
		for _, archive := range a.Archives {
			if strings.Trim(archive.SHA256, "0") == "" {
				t.Errorf("%s: the archive %s has no hash", path, archive.URL)
			}
		}
		// A visitor must not make the first administrator before the setup.
		if (slices.Contains(a.Fields, "adminUser") || slices.Contains(a.Fields, "adminEmail")) && len(a.Setup) == 0 {
			t.Errorf("%s: the app asks for an administrator, but it has no setup", path)
		}
		// The install checks an answer that only the installed app gives.
		if a.HealthContains == "" {
			t.Errorf("%s: no healthContains", path)
		}
		// The app needs no database pack.
		for _, d := range a.Databases {
			if !slices.Contains([]string{"mariadb", "postgresql", EngineNone}, d.Engine) {
				t.Errorf("%s: the engine %q is not a built-in engine", path, d.Engine)
			}
		}
	}
	if found == 0 {
		t.Fatal("plugins/packs has no app pack of Cloudfactory")
	}
}
