package actions

import (
	"fmt"
	"os"
	"strings"

	"github.com/itbm/cloudfactory/agent/internal/mesh"
)

// installerFirewallSets are the nftables sets and the map that the agent fills. The installer
// makes them, with the rules that use them (install/install.sh, firewall_rules).
var installerFirewallSets = []string{
	"set " + databaseAccessSet,
	"set service_access",
	"set " + mesh.SetPort,
	"set " + mesh.SetRange,
	"set " + mesh.SetEndpoints4,
	"set " + mesh.SetEndpoints6,
	"set " + mesh.SetNetworkAccess,
	"set " + mesh.SetMeshAccess,
	"set " + mesh.SetTransfers,
	"map " + mesh.MapMembers,
}

// installerFirewall reports whether the server has the firewall file of the installer. With no
// file, the administrator manages the firewall. It gives an error when the file does not have
// the sets that the agent fills, or does not include the files of the agent: the firewall would
// then refuse the elements, or not close what the panel shows as closed.
func (d *Deps) installerFirewall() (managed bool, err error) {
	path := d.firewallFile()
	b, err := os.ReadFile(path)
	if os.IsNotExist(err) {
		return false, nil
	}
	if err != nil {
		return false, err
	}
	content := string(b)
	need := []string{`include "` + d.firewallDir() + `/*.nft"`}
	for _, set := range installerFirewallSets {
		need = append(need, set+" {")
	}
	for _, text := range need {
		if !strings.Contains(content, text) {
			return false, fmt.Errorf("the firewall file %s does not have the rules of the installer (%s); run the installer again on this server", path, text)
		}
	}
	return true, os.MkdirAll(d.firewallDir(), 0o755)
}
