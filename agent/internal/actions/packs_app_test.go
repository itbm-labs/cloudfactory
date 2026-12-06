package actions

import (
	"os"
	"slices"
	"strings"
	"testing"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/quadlet"
)

// An app pack adds an app that uses a built-in runtime: the agent loads the pack and reports
// it, but adds no runtime, no database engine and no image rule for it.
func TestAnAppPackAddsNoRuntime(t *testing.T) {
	d, _, _ := deps(t)
	withPolicy(t, d)
	raw, err := os.ReadFile("../../../plugins/packs/example-app/pack.json")
	if err != nil {
		t.Fatal(err)
	}
	before := len(quadlet.Runtimes())
	if err := run(t)(d.SetPacks(&agentv1.SetPacksRequest{JobId: jobID, Packs: []*agentv1.Pack{signedPack(t, raw)}})); err != nil {
		t.Fatal(err)
	}
	if got := len(quadlet.Runtimes()); got != before {
		t.Errorf("%d runtimes, want %d", got, before)
	}
	if _, ok := quadlet.RuntimeOf("example-app"); ok {
		t.Error("the app pack is a runtime")
	}
	if slices.Contains(engines(), "example-app") {
		t.Error("the app pack is a database engine")
	}
	if got := d.PackStates(); len(got) != 1 || got[0].Slug != "example-app" || got[0].Version != "1.0.0" {
		t.Errorf("packs = %+v", got)
	}
	b, _ := os.ReadFile(d.imagePolicy())
	if strings.Contains(string(b), "example-app") || strings.Contains(string(b), "example.com") {
		t.Errorf("the policy has a rule for the app pack:\n%s", b)
	}
	if _, err := os.Stat(d.PacksDir + "/example-app/pack.json"); err != nil {
		t.Errorf("the agent did not keep the pack: %v", err)
	}
}
