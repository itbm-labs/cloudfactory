package quadlet

import (
	"strings"
	"testing"
)

// The virus scanner runs in gVisor with no rights, publishes only the milter port on the
// service address, reads the signatures and starts again when it stops.
func TestMailScanUnit(t *testing.T) {
	u := MailScanUnit(MailScan{Image: "ghcr.io/itbm-labs/scan:0.2.0", Gvisor: Runtime{RunscPath: "/usr/local/bin/runsc", Platform: "systrap"}, SignatureDir: "/var/lib/cf-scan/signatures"})
	for _, want := range []string{
		"ContainerName=cf-mail-scan",
		"HostName=cf-mail-scan",
		"Image=ghcr.io/itbm-labs/scan:0.2.0",
		"Pull=never",
		"GlobalArgs=--runtime=/usr/local/bin/runsc --runtime-flag=platform=systrap --runtime-flag=network=sandbox --runtime-flag=ignore-cgroups",
		"Network=" + PastaNetwork,
		"PublishPort=169.254.77.1:19028:19028",
		"Volume=/var/lib/cf-scan/signatures:/var/lib/clamav:ro",
		"Exec=/usr/local/bin/cf-mail-scan",
		"NoNewPrivileges=true",
		"DropCapability=all",
		"UserNS=keep-id",
		"ReadOnly=true",
		"Tmpfs=/tmp:rw,size=512m,mode=1777",
		"LogDriver=journald",
		"Restart=always",
		"RestartSec=10",
		"TimeoutStartSec=300",
		"MemoryMax=3G",
		"MemorySwapMax=0",
		"TasksMax=256",
		"WantedBy=default.target",
	} {
		if !strings.Contains(u, "\n"+want+"\n") {
			t.Errorf("the unit does not have %q:\n%s", want, u)
		}
	}
	if !strings.HasPrefix(u, Header) {
		t.Errorf("the unit has no header:\n%s", u)
	}
	// The limits are in [Service], because runsc ignores cgroups. The tmpfs is in that memory,
	// so it has a size limit. The signatures are never writable, and the scanner has no other
	// port.
	service := u[strings.Index(u, "[Service]"):]
	if strings.Count(u, "Tmpfs=") != 1 || !strings.Contains(service, "MemoryMax=3G") || strings.Contains(u, "PodmanArgs") || strings.Contains(u, "PidsLimit") {
		t.Errorf("the limits are not on the service:\n%s", u)
	}
	if strings.Count(u, "PublishPort=") != 1 || strings.Count(u, "Volume=") != 1 || strings.Contains(u, ":z") || strings.Contains(u, ":Z") || strings.Contains(u, "AddCapability") {
		t.Errorf("the unit gives the scanner more than it needs:\n%s", u)
	}
}
