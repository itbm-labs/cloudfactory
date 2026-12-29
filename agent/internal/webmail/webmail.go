// Package webmail gives the settings of the webmail (Bulwark) of a mail server.
//
// The webmail is on the host name of the mail server. The edge proxy sends the JMAP and DAV
// paths to the mail server, and all other paths to the webmail. The browser thus uses one
// origin for the webmail and for JMAP, and the mail server needs no CORS settings.
//
// The webmail signs in to the mail server with the address and the password of the mailbox.
// It keeps no mail. It keeps the settings of each user, encrypted with SESSION_SECRET.
package webmail

import (
	"fmt"
	"strings"

	"github.com/itbm/cloudfactory/agent/internal/caddy"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// ContainerPort is the port of the webmail in its container.
const ContainerPort = 3000

// DataDir is the directory of the webmail in its container.
const DataDir = "/app/data"

// MailPaths are the paths that the edge proxy sends to the mail server. They are the JMAP API
// that the webmail and mail programs use, and CalDAV and CardDAV for the calendars and the
// contacts. The management API of the mail server is also JMAP: the edge proxy refuses the
// sign-in of its administrator (NoAdminSignIn).
var MailPaths = []string{"/.well-known/jmap", "/jmap", "/jmap/*", "/.well-known/caldav", "/.well-known/carddav", "/dav", "/dav/*"}

// ClosedPaths are the paths of the admin dashboard and of the setup of the webmail. The edge
// proxy refuses them. The webmail itself uses the admin dashboard only to install the PGP
// plugin, on the address of its container. UserPaths are in the API of the dashboard, but
// the users need them: the rules of the webmail for the users, the code of the plugins, the public settings of the plugins, the themes
// and the images of the login page. The edge proxy lets GET requests for them through.
var UserPaths = []string{"/api/admin/policy", "/api/admin/plugins/*/bundle", "/api/admin/plugins/*/config", "/api/admin/themes/*/css", "/api/admin/themes/*/skin", "/api/admin/branding/*"}

var ClosedPaths = []string{"/admin", "/admin/*", "/api/admin", "/api/admin/*", "/setup", "/setup/*", "/api/setup", "/api/setup/*"}

// NoAdminSignIn is the pattern of an Authorization header with the user "admin", the recovery
// administrator of the mail server. A mailbox user signs in with an email address.
const NoAdminSignIn = `^\s*(?i:basic)\s+[QY][WU]R[tN][aS][WU]46`

// Routes gives the routes of the edge proxy for the host name of the mail server: the paths of
// the mail server go to mailPort, and all other paths to webmailPort.
func Routes(hostname string, webmailPort, mailPort int) caddy.Site {
	return caddy.Site{
		WebsiteID: "mail",
		Hosts:     []string{hostname},
		Primary:   hostname,
		Port:      webmailPort,
		// The management API of the mail server is JMAP, on the same paths as the mail of
		// the users. Its administrator "admin" signs in with Basic. The edge proxy refuses
		// this sign-in, so the administrator password is of no use from the internet
		// (adversarial review, finding G8-01). "YWRtaW46" is "admin:" in Base64.
		NoAuthorization: NoAdminSignIn,
		Paths: []caddy.PathRoute{
			{Paths: MailPaths, Port: mailPort},
			{Paths: UserPaths, Methods: []string{"GET", "HEAD"}, Port: webmailPort},
			{Paths: ClosedPaths},
		},
	}
}

// Env gives the environment file of the webmail container. secret is the key of the settings
// of the users and of the sessions: 32 or more characters. extraCA is the file in the container
// with an added certificate authority, for a host name that has a certificate of the panel CA.
// It is empty for a certificate of a public CA.
//
// adminPassword is the password of the admin dashboard of the webmail: 32 or more characters.
// The start script of the image uses it to install the PGP plugin. No person uses it.
func Env(hostname, secret, adminPassword, extraCA string) (string, error) {
	if err := validate.Domain(hostname); err != nil {
		return "", err
	}
	if len(secret) < 32 || strings.ContainsAny(secret, "\n\r") {
		return "", fmt.Errorf("the secret of the webmail must have 32 or more characters")
	}
	if len(adminPassword) < 32 || strings.ContainsAny(adminPassword, "\n\r") || adminPassword == secret {
		return "", fmt.Errorf("the admin password of the webmail must have 32 or more characters, and differ from the secret")
	}
	lines := []string{
		"HOSTNAME=0.0.0.0",
		fmt.Sprintf("PORT=%d", ContainerPort),
		"APP_NAME=Webmail",
		"LOGIN_COMPANY_NAME=" + hostname,
		// The webmail examines each sign-in on the mail server, through the edge proxy.
		"JMAP_SERVER_URL=https://" + hostname,
		"STALWART_FEATURES=true",
		"SESSION_SECRET=" + secret,
		"SETTINGS_SYNC_ENABLED=true",
		// No data about the server goes to the makers of the webmail. The administrator of the
		// panel cannot change this in the webmail.
		"BULWARK_TELEMETRY=off",
		// The webmail does not ask for updates: the panel updates the image.
		"BULWARK_UPDATE_CHECK=off",
		// The administrator of the mail server is not a person: the agent uses it. Thus the
		// rights of that account do not open the admin dashboard of the webmail.
		"STALWART_ADMIN_ACCESS=off",
		// The start script of the image signs in to the admin dashboard with this password and
		// installs the PGP plugin. The edge proxy refuses the paths of the dashboard.
		"ADMIN_PASSWORD=" + adminPassword,
	}
	if extraCA != "" {
		lines = append(lines, "NODE_EXTRA_CA_CERTS="+extraCA)
	}
	return strings.Join(lines, "\n") + "\n", nil
}
