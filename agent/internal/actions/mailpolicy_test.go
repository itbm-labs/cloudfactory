package actions

import (
	"testing"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
)

func TestThePolicyOfAMailDomainChecksItsValues(t *testing.T) {
	d := mailDeps(t)
	rule := func(localPart, sender string) *agentv1.MailSenderRule {
		return &agentv1.MailSenderRule{LocalPart: localPart, Sender: sender}
	}
	many := make([]*agentv1.MailSenderRule, mailMaxSenderRules+1)
	for i := range many {
		many[i] = rule("", "@example.org")
	}
	for name, req := range map[string]*agentv1.SetMailDomainPolicyRequest{
		"a domain with a space":          {Domain: "a b.example"},
		"a catch-all address":            {Domain: "acme.example.com", CatchAll: "info@acme.example.com"},
		"a catch-all address with a tag": {Domain: "acme.example.com", CatchAll: "info+all"},
		"a sender with a star":           {Domain: "acme.example.com", SenderRules: []*agentv1.MailSenderRule{rule("", "*@example.org")}},
		"a sender with no domain":        {Domain: "acme.example.com", SenderRules: []*agentv1.MailSenderRule{rule("", "news")}},
		"no sender":                      {Domain: "acme.example.com", SenderRules: []*agentv1.MailSenderRule{rule("info", "")}},
		"a mailbox with a tag":           {Domain: "acme.example.com", SenderRules: []*agentv1.MailSenderRule{rule("info+x", "@example.org")}},
		"two lines":                      {Domain: "acme.example.com", SenderRules: []*agentv1.MailSenderRule{rule("", "@example.org\n@example.net")}},
		"too many rules":                 {Domain: "acme.example.com", SenderRules: many},
	} {
		if _, err := d.SetMailDomainPolicy(req); err == nil {
			t.Errorf("SetMailDomainPolicy accepted %s", name)
		}
	}
	for name, req := range map[string]*agentv1.SetMailDomainPolicyRequest{
		"no policy": {Domain: "acme.example.com"},
		"a policy": {Domain: "acme.example.com", CatchAll: "info", SenderRules: []*agentv1.MailSenderRule{
			rule("", "@example.org"), rule("info", "news@example.net"), {Sender: "@friend.example", Allow: true},
		}},
	} {
		job, err := d.SetMailDomainPolicy(req)
		if err != nil || job.Key != mailKey || len(job.Steps) != 2 || job.Steps[0].Name != "Set catch-all address" || job.Steps[1].Name != "Set sender rules" {
			t.Errorf("%s: %+v, err %v", name, job, err)
		}
	}
}
