package quadlet

import (
	"fmt"
	"strings"
)

// The virus scan of incoming mail (docs/architecture.md#virus-scan-of-incoming-mail). The Unix
// user cf-mail-scan runs clamd and clamav-milter in one container of the image of the malware
// scanner. The mail server sends each message from the internet to clamav-milter.

// MailScan is the input for the unit of the virus scanner of a mail server.
type MailScan struct {
	Image  string
	Gvisor Runtime
	// SignatureDir holds the signatures of the malware scanner. Only cf-scan can write it.
	SignatureDir string
}

// MailScanCommand is the start script of the virus scanner in the image of the malware scanner
// (images/scan/mail-scan.sh). It starts clamd, and then clamav-milter when clamd is ready.
const MailScanCommand = "/usr/local/bin/cf-mail-scan"

// MailScanUnit gives the container unit of the virus scanner. The scanner opens no
// connection: it only answers the mail server. The signatures are read-only.
func MailScanUnit(m MailScan) string {
	lines := []string{
		"[Unit]",
		"Description=Cloudfactory virus scan of incoming mail",
		"",
		"[Container]",
		"ContainerName=cf-mail-scan",
		// clamav-milter writes the host name in the header X-Virus-Scanned.
		"HostName=cf-mail-scan",
		"Image=" + m.Image,
		"Pull=never",
		"GlobalArgs=" + m.Gvisor.GlobalArgs(),
		"Network=" + PastaNetwork,
		// Only the mail server connects to the scanner. The firewall lets only root and the
		// Unix user of the mail server (the set service_access) connect to the port. The
		// firewall rules of the mail server also refuse the edge proxy, which can connect to
		// the other ports on ServiceAddress.
		fmt.Sprintf("PublishPort=%s:%d:%d", ServiceAddress, MailScanPort, MailScanPort),
		// The scanner reads the signatures that cf-scan updates. As in the scan of a website,
		// the volume does not change the label: the unit of the update gives it.
		"Volume=" + m.SignatureDir + ":" + ScanSignatures + ":ro",
		"Exec=" + MailScanCommand,
		"NoNewPrivileges=true",
		"DropCapability=all",
		// clamd and clamav-milter run as cf-mail-scan.
		"UserNS=keep-id",
		"ReadOnly=true",
		// clamd keeps its socket in /tmp. clamav-milter keeps each message in /tmp, and clamd
		// keeps the files that it extracts from a message there. The tmpfs uses the memory of
		// the service (MemoryMax), so it has a size limit. When /tmp is full, only that scan
		// fails: the mail server asks the sender of that message to send it again later.
		"Tmpfs=/tmp:rw,size=512m,mode=1777",
		"LogDriver=journald",
		"",
		"[Service]",
		"Restart=always",
		"RestartSec=10",
		// The image is on the server (Pull=never): the start only examines it.
		"TimeoutStartSec=300",
		// The limits are on the cgroup of the service (Runtime.GlobalArgs). The memory of the
		// scanner:
		//   - about 1 GB for the signatures in clamd;
		//   - up to 512 MB for the messages and the extracted files in /tmp (Tmpfs);
		//   - the scans of the 4 threads of clamd (MaxThreads in images/scan/clamd.conf);
		//   - the memory of gVisor.
		"MemoryMax=3G",
		"MemorySwapMax=0",
		"TasksMax=256",
		"",
		"[Install]",
		"WantedBy=default.target",
		"",
	}
	return Header + strings.Join(lines, "\n")
}
