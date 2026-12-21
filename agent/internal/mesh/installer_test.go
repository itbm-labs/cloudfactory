package mesh

import (
	"os"
	"strings"
	"testing"

	"github.com/itbm/cloudfactory/agent/internal/quadlet"
)

// The installer makes the firewall rules of the mesh, of the networks and of the transfers
// (install/install.sh, firewall_rules). The agent fills only the sets and the map. This test
// compares the names, the addresses and the sequence of the rules with the values of the agent.
func TestTheInstallerHasTheRules(t *testing.T) {
	b, err := os.ReadFile("../../../install/install.sh")
	if err != nil {
		t.Fatal(err)
	}
	script := strings.ReplaceAll(string(b), "$DATABASE_CLIENT_ADDRESS", quadlet.DatabaseClientAddress)
	if !strings.Contains(script, "wireguard-tools") {
		t.Error("the installer does not install the package wireguard-tools")
	}
	const iface = `iifname "` + Interface + `"`
	for name, rules := range map[string][]string{
		"set " + SetPort:          {"typeof udp dport"},
		"set " + SetRange:         {"typeof ip daddr", "flags interval"},
		"set " + SetEndpoints4:    {"typeof ip saddr"},
		"set " + SetEndpoints6:    {"typeof ip6 saddr"},
		"set " + SetNetworkAccess: {"typeof meta skuid . ip daddr . tcp dport"},
		"set " + SetMeshAccess:    {"typeof ip saddr . ip daddr . tcp dport"},
		"set " + SetTransfers:     {"typeof ip saddr . ip daddr . tcp dport", "flags timeout"},
		"map " + MapMembers:       {"typeof ip daddr . tcp dport : ip daddr . tcp dport"},
		"chain mesh_input_nat": {
			"type nat hook input priority 100;",
			iface + " ct status dnat snat ip to " + quadlet.DatabaseClientAddress,
		},
		"chain mesh_input": {
			"icmp type echo-request limit rate 50/second accept",
			"ct state new ct status dnat ip saddr . ct original ip daddr . ct original proto-dst @" + SetMeshAccess + " accept",
			"ct state new ip saddr . ip daddr . tcp dport @" + SetTransfers + " accept",
			"drop",
		},
		"chain mesh_forward": {
			"type filter hook forward priority filter; policy accept;",
			iface + " drop",
			`oifname "` + Interface + `" drop`,
		},
		// The rules of the tunnels are before the rules of the public ports.
		"chain input": {
			"iif lo accept",
			"udp dport @" + SetPort + " ip saddr @" + SetEndpoints4 + " accept",
			"udp dport @" + SetPort + " ip6 saddr @" + SetEndpoints6 + " accept",
			iface + " jump mesh_input",
			"meta l4proto { icmp, ipv6-icmp } accept",
		},
		// The rule of the members is before the rules that close the service address. The rules
		// that refuse the mesh range are before the jump to the chain "websites".
		"chain output": {
			"ct state new meta l4proto tcp ct status dnat meta skuid . ct original ip daddr . ct original proto-dst @" + SetNetworkAccess + " accept",
			"ct state new ip daddr $SERVICE_ADDRESS tcp dport != 19432 meta skuid != { 0, $edge_uid } reject with tcp reset",
			"ct state new ct status dnat ct original ip daddr @" + SetRange + " meta skuid != 0 jump refuse",
			"ct state new meta skuid . ip daddr . tcp dport @" + SetNetworkAccess + " accept",
			"ct state new ip daddr @" + SetRange + " meta skuid != 0 jump refuse",
			"ct state new meta skuid $WEBSITE_UID_MIN-$WEBSITE_UID_MAX jump websites",
		},
		// The address change of the members is before the redirects.
		"chain prerouting": {
			iface + " dnat ip to ip daddr . tcp dport map @" + MapMembers,
			"tcp dport 80 redirect to :8080$dns_redirect",
		},
		"chain output_nat": {
			"dnat ip to ip daddr . tcp dport map @" + MapMembers,
			"fib daddr type local tcp dport 80 redirect to :8080",
		},
		"chain postrouting_nat": {
			"oif lo ct status dnat ct original ip daddr @" + SetRange + " snat ip to " + quadlet.DatabaseClientAddress,
		},
	} {
		_, rest, ok := strings.Cut(script, "\n  "+name+" {\n")
		if !ok {
			t.Errorf("the installer has no %q", name)
			continue
		}
		block, _, _ := strings.Cut(rest, "\n  }\n")
		lines := strings.Split(block, "\n")
		i := 0
		for _, rule := range rules {
			for i < len(lines) && strings.TrimSpace(lines[i]) != rule {
				i++
			}
			if i == len(lines) {
				t.Errorf("%s: no line %q after the rules before it", name, rule)
				break
			}
		}
	}
}
