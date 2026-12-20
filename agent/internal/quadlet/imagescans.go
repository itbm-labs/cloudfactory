package quadlet

import "strings"

// The vulnerability scans of the images (docs/image-scans.md). The Unix user cf-vulnscan
// updates the database of Grype with this unit. The scan itself runs in a container of the
// website user (actions.ScanImageForVulnerabilities), with no unit.

// VulnScan is the database update of the vulnerability scanner.
type VulnScan struct {
	Image  string
	Gvisor Runtime
	// DatabaseDir holds the database. The website users can read it, and only cf-vulnscan can
	// write it.
	DatabaseDir string
}

// VulnScanDatabase is the directory of the database in the container of the scanner.
const VulnScanDatabase = "/var/lib/grype"

// VulnScanUnit gives the unit that updates the database one time and stops: the script
// cf-vulnscan-update in the image of the scanner. It has no [Install] section, so it starts
// only when the agent starts it before a scan.
func VulnScanUnit(s VulnScan) string {
	lines := []string{
		"[Unit]",
		"Description=Cloudfactory vulnerability database update",
		"",
		"[Container]",
		"ContainerName=cf-vulnscan-update",
		"Image=" + s.Image,
		"Pull=never",
		"GlobalArgs=" + s.Gvisor.GlobalArgs(),
		// Grype gets the database from grype.anchore.io.
		"Network=" + PastaNetwork,
		// The label is shared ("z"), because the containers of the websites read the database
		// too.
		"Volume=" + s.DatabaseDir + ":" + VulnScanDatabase + ":z",
		"Exec=cf-vulnscan-update",
		"NoNewPrivileges=true",
		"DropCapability=all",
		// Grype runs as cf-vulnscan, so the files of the database have that owner.
		"UserNS=keep-id",
		"ReadOnly=true",
		// The script puts the temporary files of the download in the database directory, on
		// the disk. The database is approximately 3.5 GB.
		"Tmpfs=/tmp",
		"",
		"[Service]",
		"Type=oneshot",
		// The first update gets approximately 220 MB and writes approximately 3.5 GB.
		"TimeoutStartSec=3600",
		"",
	}
	return Header + strings.Join(lines, "\n")
}
