package actions

import (
	"encoding/json"
	"os"
	"testing"
)

// The cases of schema/dns-record-vectors.json: the checks of the record types that one pattern
// cannot do. The panel has the same test (DnsRecordTypesTest), so that the agent writes each
// record that the panel keeps, and refuses each record that the panel refuses.
func TestRenderRecordAgreesWithThePanel(t *testing.T) {
	b, err := os.ReadFile("../../../schema/dns-record-vectors.json")
	if err != nil {
		t.Fatal(err)
	}
	var vectors struct {
		Records []struct {
			Type, Name, Value string
			Priority          int
			Stored            *string
		}
	}
	if err := json.Unmarshal(b, &vectors); err != nil {
		t.Fatal(err)
	}
	if len(vectors.Records) == 0 {
		t.Fatal("the file has no cases")
	}
	for _, c := range vectors.Records {
		if c.Stored != nil {
			if _, err := renderRecord("example.com", dnsRecord{Name: c.Name, Type: c.Type, TTL: 3600, Value: *c.Stored, Priority: c.Priority}); err != nil {
				t.Errorf("%s %s %d %q: the agent refuses the value that the panel keeps: %v", c.Name, c.Type, c.Priority, *c.Stored, err)
			}
			continue
		}
		if line, err := renderRecord("example.com", dnsRecord{Name: c.Name, Type: c.Type, TTL: 3600, Value: c.Value, Priority: c.Priority}); err == nil {
			t.Errorf("%s %s %d %q: the agent accepts a record that the panel refuses: %s", c.Name, c.Type, c.Priority, c.Value, line)
		}
	}
}
