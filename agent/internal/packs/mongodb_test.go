package packs

import "testing"

// The example MongoDB pack (plugins/packs/mongodb) follows the contract. A server can have it
// next to the example MySQL pack.
func TestTheMongoDBPackFollowsTheContract(t *testing.T) {
	m, err := Parse(phpPack(t, "mongodb"))
	if err != nil {
		t.Fatal(err)
	}
	if !m.IsDatabase() || m.Contract != Contract2 || m.Slug != "mongodb" || m.Name != "MongoDB" {
		t.Errorf("manifest = %+v", m)
	}
	if m.Database.Contract != DatabaseContract || m.Database.PortNumber() != 27017 || m.Database.DataDir != "/data/db" {
		t.Errorf("database = %+v", m.Database)
	}
	if img, ok := m.Image("9.0"); !ok || img.Repository() != "ghcr.io/example/cf-mongodb" || img.SupportEndsAt != "2031-10-31" {
		t.Errorf("image 9.0 = %+v %v", img, ok)
	}
	mongodb, err := Check(phpPack(t, "mongodb"), "", "")
	if err != nil {
		t.Fatal(err)
	}
	mysql, err := Check(phpPack(t, "mysql"), "", "")
	if err != nil {
		t.Fatal(err)
	}
	if err := CheckSet([]Pack{mysql, mongodb}); err != nil {
		t.Errorf("the two example database packs: %v", err)
	}
}
