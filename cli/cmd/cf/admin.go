package main

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"net"
	"net/http"
	"net/url"
	"os"
	"strconv"
	"strings"

	"github.com/itbm/cloudfactory/cli/internal/client"
)

// websiteSet changes the plan, the application or the limits of a website (FR-202).
func (a *app) websiteSet(ctx context.Context, args []string) error {
	if err := need(args, 1, "a website"); err != nil {
		return err
	}
	w, err := a.api.FindWebsite(ctx, args[0])
	if err != nil {
		return err
	}
	fs := flag.NewFlagSet("set", flag.ContinueOnError)
	plan := fs.String("plan", "", "a plan ID. The website gets the limits of the plan.")
	appName := fs.String("application", "", "the name of the application that the website shows, for example WordPress")
	vcpus := fs.Float64("vcpus", 0, "the CPU limit in vCPUs")
	memory := fs.Int64("memory-mb", 0, "the memory limit in MB")
	disk := fs.Int64("disk-gb", 0, "the disk limit in GB")
	io := fs.Int64("io-mb", 0, "the disk I/O limit in MB each second")
	processes := fs.Int64("processes", 0, "the largest number of processes")
	if err := fs.Parse(args[1:]); err != nil {
		return err
	}
	body := map[string]any{}
	if *plan != "" {
		body["planId"] = *plan
	}
	if *appName != "" {
		body["application"] = *appName
	}
	// The API needs all limits together. A limit that is not given keeps its value.
	if *vcpus > 0 || *memory > 0 || *disk > 0 || *io > 0 || *processes > 0 {
		limits := map[string]any{}
		for k, v := range w.Limits {
			limits[k] = v
		}
		set := func(key string, v float64) {
			if v > 0 {
				limits[key] = v
			}
		}
		set("vcpus", *vcpus)
		set("memoryBytes", float64(*memory<<20))
		set("diskBytes", float64(*disk<<30))
		set("diskIoBytesPerSecond", float64(*io<<20))
		set("processes", float64(*processes))
		body["limits"] = limits
	}
	if len(body) == 0 {
		return errors.New("give --plan, --application or a limit")
	}
	return a.change(ctx, http.MethodPatch, "/websites/"+w.ID, body)
}

// credentialNames are the restic environment variables that the panel accepts
// (BackupController::CREDENTIAL_NAMES). The SSH key of an SFTP server comes from files
// (--ssh-key and --known-hosts).
var credentialNames = []string{
	"AWS_ACCESS_KEY_ID", "AWS_SECRET_ACCESS_KEY", "AWS_DEFAULT_REGION",
	"B2_ACCOUNT_ID", "B2_ACCOUNT_KEY",
	"AZURE_ACCOUNT_NAME", "AZURE_ACCOUNT_KEY", "AZURE_ACCOUNT_SAS",
	"GOOGLE_PROJECT_ID", "GOOGLE_ACCESS_TOKEN",
	"RESTIC_REST_USERNAME", "RESTIC_REST_PASSWORD",
}

// backupPolicy shows or changes the backup policy (FR-902). The credentials come from the
// environment, so that they are not in the shell history or in the process list.
func (a *app) backupPolicy(ctx context.Context, args []string) error {
	var policy map[string]any
	if err := a.api.Do(ctx, http.MethodGet, "/backup-policy", nil, nil, &policy); err != nil {
		return err
	}
	if len(args) > 0 && args[0] == "password" {
		// Audit finding S2: each server has its own restic repository and password. Keep a
		// copy in a safe place: without it, nobody can restore the backups of that server.
		var out struct {
			Repositories []map[string]any `json:"repositories"`
		}
		if err := a.api.Do(ctx, http.MethodGet, "/backup-policy/repository-password", nil, nil, &out); err != nil {
			return err
		}
		if a.json {
			return a.printJSON(out)
		}
		a.table(out.Repositories, []string{"server", "repository", "password"})
		return nil
	}
	if len(args) == 0 || args[0] != "set" {
		if a.json {
			return a.printJSON(policy)
		}
		fmt.Fprintf(a.out, "Keep:        %s daily, %s weekly, %s monthly, and all backups of the last %s hours\nTime (UTC):  %s\nTarget:      %s\nCredentials: %s\n",
			cell(policy["daily"]), cell(policy["weekly"]), cell(policy["monthly"]), cell(policy["hourly"]), cell(policy["time"]), cell(policy["target"]), cell(policy["credentialNames"]))
		return nil
	}
	fs := flag.NewFlagSet("policy set", flag.ContinueOnError)
	daily := fs.Int("daily", -1, "the number of daily snapshots to keep")
	weekly := fs.Int("weekly", -1, "the number of weekly snapshots to keep")
	monthly := fs.Int("monthly", -1, "the number of monthly snapshots to keep")
	hourly := fs.Int("hourly", -1, "for the plans with more than one backup each day: keep all backups of this number of last hours")
	at := fs.String("time", "", "the time of the nightly backups, in UTC, as HH:MM")
	target := fs.String("target", "", `the restic repository, for example "s3:s3.amazonaws.com/bucket/path" or "sftp:user@host:/path"`)
	fromEnv := fs.Bool("credentials-from-env", false, "send the credentials from the environment, for example AWS_ACCESS_KEY_ID")
	sshKey := fs.String("ssh-key", "", "an SFTP server: the file of the private SSH key, with no passphrase")
	knownHosts := fs.String("known-hosts", "", "an SFTP server: the file with the host keys of the server, for example from ssh-keyscan")
	remove := fs.Bool("remove-credentials", false, "remove the credentials")
	if err := fs.Parse(args[1:]); err != nil {
		return err
	}
	if (*sshKey == "") != (*knownHosts == "") {
		return errors.New("give --ssh-key and --known-hosts together")
	}
	body := map[string]any{}
	for _, k := range []string{"daily", "weekly", "monthly", "hourly", "time", "target"} {
		body[k] = policy[k]
	}
	for k, v := range map[string]int{"daily": *daily, "weekly": *weekly, "monthly": *monthly, "hourly": *hourly} {
		if v >= 0 {
			body[k] = v
		}
	}
	if *at != "" {
		body["time"] = *at
	}
	if *target != "" {
		body["target"] = *target
	}
	switch {
	case *remove:
		body["credentials"] = map[string]string{}
	case *fromEnv || *sshKey != "":
		creds := map[string]string{}
		for _, k := range credentialNames {
			if v := os.Getenv(k); v != "" && *fromEnv {
				creds[k] = v
			}
		}
		// The SSH key and the host keys have more than one line, so they come from files.
		for name, file := range map[string]string{"SFTP_PRIVATE_KEY": *sshKey, "SFTP_KNOWN_HOSTS": *knownHosts} {
			if file == "" {
				continue
			}
			b, err := os.ReadFile(file)
			if err != nil {
				return err
			}
			creds[name] = string(b)
		}
		if len(creds) == 0 {
			return fmt.Errorf("set the credentials in the environment first, for example AWS_ACCESS_KEY_ID; the names are %s", strings.Join(credentialNames, ", "))
		}
		body["credentials"] = creds
	}
	var out map[string]any
	if err := a.api.Do(ctx, http.MethodPut, "/backup-policy", nil, body, &out); err != nil {
		return err
	}
	if a.json {
		return a.printJSON(out)
	}
	fmt.Fprintln(a.out, "The backup policy is saved.")
	return nil
}

// findServer gets a server by its ID or by its name.
func (a *app) findServer(ctx context.Context, ref string) (map[string]any, error) {
	rows, err := client.All[map[string]any](ctx, a.api, "/servers", nil)
	if err != nil {
		return nil, err
	}
	for _, s := range rows {
		if s["id"] == ref || s["name"] == ref {
			return s, nil
		}
	}
	return nil, fmt.Errorf("there is no server %s", ref)
}

// server shows or changes one server (FR-1111 to FR-1113).
func (a *app) server(ctx context.Context, sub string, args []string) error {
	if err := need(args, 1, "a server"); err != nil {
		return err
	}
	s, err := a.findServer(ctx, args[0])
	if err != nil {
		return err
	}
	path := fmt.Sprintf("/servers/%v", s["id"])
	fs := flag.NewFlagSet(sub, flag.ContinueOnError)
	switch sub {
	case "get":
		if a.json {
			return a.printJSON(s)
		}
		for _, k := range []string{"name", "id", "state", "roles", "location", "serverGroupId", "acceptsWebsites", "dnsName", "addresses", "agentAddress", "os", "kernel", "agentVersion", "podmanVersion", "gvisorVersion", "gvisorPlatform", "updatePolicy", "maintenanceWindow", "rebootRequired"} {
			fmt.Fprintf(a.out, "%-18s %s\n", k+":", cell(s[k]))
		}
		a.connection(s)
		if updates, ok := s["pendingUpdates"].([]any); ok && len(updates) > 0 {
			fmt.Fprintln(a.out, "Pending updates:")
			for _, u := range updates {
				m, _ := u.(map[string]any)
				note := ""
				if m["security"] == true {
					note = " (security)"
				}
				if m["containerTool"] == true {
					note = " (container tool: use cf servers update SERVER --policy tools)"
				}
				fmt.Fprintf(a.out, "  %s %s -> %s%s\n", cell(m["name"]), cell(m["from"]), cell(m["to"]), note)
			}
		}
		return nil
	case "set":
		policy := fs.String("update-policy", "", "security, all or manual")
		window := fs.String("window", "", "the maintenance window, for example 02:00-05:00")
		platform := fs.String("gvisor-platform", "", "systrap or kvm")
		roles := fs.String("roles", "", "the roles of the server, for example web,database,dns")
		dnsName := fs.String("dns-name", "", "the host name of the server as a name server, for example ns1.example.com")
		noDNSName := fs.Bool("no-dns-name", false, "remove the name server host name")
		group := fs.String("group", "", "the server group of the server, by name or ID")
		noGroup := fs.Bool("no-group", false, "remove the server from its group")
		accept := fs.Bool("accept-websites", true, "false: the panel puts no new website on the server")
		if err := fs.Parse(args[1:]); err != nil {
			return err
		}
		body := map[string]any{}
		if err := a.serverGroupFlags(ctx, fs, *group, *noGroup, *accept, body); err != nil {
			return err
		}
		for k, v := range map[string]string{"updatePolicy": *policy, "maintenanceWindow": *window, "gvisorPlatform": *platform, "dnsName": *dnsName} {
			if v != "" {
				body[k] = v
			}
		}
		if *roles != "" {
			body["roles"] = strings.Split(*roles, ",")
		}
		if *noDNSName {
			body["dnsName"] = nil
		}
		if len(body) == 0 {
			return errors.New("give --update-policy, --window, --gvisor-platform, --roles, --dns-name, --no-dns-name, --group, --no-group or --accept-websites=true|false")
		}
		return a.change(ctx, http.MethodPatch, path, body)
	case "mail":
		hostname := fs.String("hostname", "", "the host name of the mail server, for example mail.example.net")
		if err := fs.Parse(args[1:]); err != nil {
			return err
		}
		if *hostname == "" {
			return errors.New("give --hostname with the host name of the mail server")
		}
		return a.change(ctx, http.MethodPut, path+"/mail", map[string]any{"hostname": *hostname})
	case "mail-settings":
		return a.mailSettings(ctx, s, path, fs, args[1:])
	case "mail-logs":
		return a.searchMailLogs(ctx, path+"/mail/logs", true, args[1:])
	case "update":
		policy := fs.String("policy", "", `security, all, or tools for the held container tools. The default is the policy of the server.`)
		if err := fs.Parse(args[1:]); err != nil {
			return err
		}
		var body any
		if *policy != "" {
			body = map[string]string{"policy": *policy}
		}
		return a.change(ctx, http.MethodPost, path+"/install-updates", body)
	case "access-log":
		return a.searchLogs(ctx, path+"/access-log", false, args[1:])
	case "reboot":
		return a.change(ctx, http.MethodPost, path+"/reboot", nil)
	case "update-agent":
		downgrade := fs.Bool("allow-downgrade", false, "allow an older version")
		if err := fs.Parse(args[1:]); err != nil {
			return err
		}
		body := map[string]any{}
		if *downgrade {
			body["allowDowngrade"] = true
		}
		return a.change(ctx, http.MethodPost, path+"/update-agent", body)
	case "check":
		// The panel connects to the agent now and gives the server with the result.
		var out map[string]any
		if err := a.api.Do(ctx, http.MethodPost, path+"/check-connection", nil, nil, &out); err != nil {
			return err
		}
		reason, _ := out["connectionError"].(string)
		if a.json {
			if err := a.printJSON(out); err != nil {
				return err
			}
			if reason != "" {
				return fmt.Errorf("the panel cannot connect to %s", cell(out["name"]))
			}
			return nil
		}
		if reason != "" {
			a.connection(out)
			return fmt.Errorf("the panel cannot connect to %s", cell(out["name"]))
		}
		fmt.Fprintf(a.out, "The panel can connect to %s at %s.\n", cell(out["name"]), cell(out["agentAddress"]))
		return nil
	case "remove", "rm":
		atProvider := fs.Bool("at-provider", false, "also delete the server at its cloud provider, when the panel made it there")
		if err := fs.Parse(args[1:]); err != nil {
			return err
		}
		var q url.Values
		if *atProvider {
			q = url.Values{"atProvider": {"1"}}
		}
		// The panel refuses a server that has websites, and the server of the panel.
		if err := a.api.Do(ctx, http.MethodDelete, path, q, nil, nil); err != nil {
			return err
		}
		if *atProvider {
			fmt.Fprintf(a.out, "Deleted the server %s at its provider, and removed it from the panel.\n", cell(s["name"]))
			return nil
		}
		fmt.Fprintf(a.out, "The server %s is removed from the panel. The panel did not change the server itself.\n", cell(s["name"]))
		return nil
	}
	return fmt.Errorf("unknown command servers %s", sub)
}

// connection prints the reason when the panel cannot connect to the agent of a server. Then
// the jobs of the server fail.
func (a *app) connection(s map[string]any) {
	reason, _ := s["connectionError"].(string)
	if reason == "" {
		return
	}
	fmt.Fprintf(a.out, "The panel cannot connect to this server at %s: %s\n", cell(s["agentAddress"]), reason)
	fmt.Fprintln(a.out, "Make sure that the panel can find this address and that port 7443 of the server is open for the panel.")
	fmt.Fprintln(a.out, "If the address is wrong, remove the server (cf servers remove SERVER) and join it again with --address.")
}

// images lists, adds and changes runtime images (FR-307, FR-1110).
func (a *app) images(ctx context.Context, sub string, args []string) error {
	fs := flag.NewFlagSet(sub, flag.ContinueOnError)
	var command multi
	port := fs.Int("port", 0, "custom image: the HTTP port in the container. The default is 8080.")
	fs.Var(&command, "arg", "custom image: one argument of the start command. Give it one time for each argument.")
	policy := fs.String("policy", "", "the update policy: automatic, security_automatic or manual")
	switch sub {
	case "list", "ls":
		return a.list(ctx, "/images", nil, []string{"id", "name", "tag", "availableTag", "policy", "signatureVerified", "containerPort"})
	case "add":
		name := fs.String("name", "", "a name for the image")
		reference := fs.String("reference", "", `the image, for example "registry.example.com/team/app"`)
		tag := fs.String("tag", "latest", "the tag")
		if err := fs.Parse(args); err != nil {
			return err
		}
		if *policy == "" {
			*policy = "manual"
		}
		body := map[string]any{"name": *name, "reference": *reference, "tag": *tag, "policy": *policy}
		if *port > 0 {
			body["containerPort"] = *port
		}
		if len(command) > 0 {
			body["command"] = []string(command)
		}
		return a.show(ctx, http.MethodPost, "/images", body)
	case "set":
		if err := need(args, 1, "an image ID"); err != nil {
			return err
		}
		noCommand := fs.Bool("no-command", false, "custom image: use the command of the image")
		if err := fs.Parse(args[1:]); err != nil {
			return err
		}
		body := map[string]any{}
		if *policy != "" {
			body["policy"] = *policy
		}
		if *port > 0 {
			body["containerPort"] = *port
		}
		if len(command) > 0 {
			body["command"] = []string(command)
		}
		if *noCommand {
			body["command"] = nil
		}
		if len(body) == 0 {
			return errors.New("give --policy, --port, --arg or --no-command")
		}
		return a.show(ctx, http.MethodPatch, "/images/"+url.PathEscape(args[0]), body)
	case "check":
		if err := need(args, 1, "an image ID"); err != nil {
			return err
		}
		return a.show(ctx, http.MethodPost, "/images/"+url.PathEscape(args[0])+"/check", nil)
	case "scan":
		if err := need(args, 1, "an image ID"); err != nil {
			return err
		}
		return a.startImageScan(ctx, "/images/"+url.PathEscape(args[0])+"/scan", args[0], "cf images vulnerabilities "+args[0])
	case "vulnerabilities", "vulns":
		if err := need(args, 1, "an image ID"); err != nil {
			return err
		}
		image, err := a.findImage(ctx, args[0])
		if err != nil {
			return err
		}
		return a.showImageScan(ctx, image["imageScan"])
	}
	return fmt.Errorf("unknown command images %s", sub)
}

// show sends a request and prints the main fields of the answer.
func (a *app) show(ctx context.Context, method, path string, body any) error {
	var out map[string]any
	if err := a.api.Do(ctx, method, path, nil, body, &out); err != nil {
		return err
	}
	if data, ok := out["data"].(map[string]any); ok {
		out = data
	}
	if a.json {
		return a.printJSON(out)
	}
	for _, k := range []string{"id", "name", "tag", "availableTag", "policy", "containerPort", "command", "checkError"} {
		if v, ok := out[k]; ok {
			fmt.Fprintf(a.out, "%-14s %s\n", k+":", cell(v))
		}
	}
	return nil
}

// sftp shows or sets the SFTP access of a website (spec section 10) and its SSH shell
// (docs/security.md#the-ssh-shell).
func (a *app) sftp(ctx context.Context, sub string, args []string) error {
	if err := need(args, 1, "a website"); err != nil {
		return err
	}
	w, err := a.api.FindWebsite(ctx, args[0])
	if err != nil {
		return err
	}
	if w.Sftp == nil {
		return errors.New("this panel has no SFTP")
	}
	switch sub {
	case "get":
		if a.json {
			return a.printJSON(w.Sftp)
		}
		host := "-"
		if w.Sftp.Host != nil {
			host = *w.Sftp.Host
		}
		shell := onOff(w.Sftp.Shell)
		if w.Sftp.Shell && !w.Sftp.Enabled {
			shell = "on (it has no effect while SFTP is off)"
		}
		fmt.Fprintf(a.out, "SFTP:     %s\nShell:    %s\nAddress:  sftp://%s@%s:%d\n", onOff(w.Sftp.Enabled), shell, w.Sftp.Username, host, w.Sftp.Port)
		if w.Sftp.Enabled && w.Sftp.Shell {
			fmt.Fprintf(a.out, "SSH:      %s\n", sshCommand(w.Sftp.Username, host, w.Sftp.Port))
		}
		fmt.Fprintf(a.out, "SSH keys: %d (SFTP accepts keys only)\n", len(w.Sftp.AuthorizedKeys))
		for _, k := range w.Sftp.AuthorizedKeys {
			fmt.Fprintf(a.out, "  %s\n", k)
		}
		return nil
	case "set":
		fs := flag.NewFlagSet("set", flag.ContinueOnError)
		on := fs.Bool("on", false, "turn SFTP on")
		off := fs.Bool("off", false, "turn SFTP off")
		shell := fs.Bool("shell", false, "turn on the SSH shell: a shell, commands such as rsync and Git, and SFTP run in the container of the website. The plan must include it.")
		noShell := fs.Bool("no-shell", false, "turn off the SSH shell")
		noKeys := fs.Bool("no-keys", false, "remove all SSH keys")
		var keyFiles multi
		fs.Var(&keyFiles, "key-file", "a file with one or more OpenSSH public keys, for example ~/.ssh/id_ed25519.pub. The keys replace the old keys.")
		if err := fs.Parse(args[1:]); err != nil {
			return err
		}
		if *on && *off {
			return errors.New("give --on or --off, not both")
		}
		if *shell && *noShell {
			return errors.New("give --shell or --no-shell, not both")
		}
		body := map[string]any{"enabled": w.Sftp.Enabled || *on}
		if *off {
			body["enabled"] = false
		}
		// With no --shell and no --no-shell, the website keeps its SSH shell. When SFTP goes on,
		// the panel turns off a shell that the plans or the image do not allow.
		if *shell || *noShell {
			body["shell"] = *shell
		}
		if *noKeys {
			body["authorizedKeys"] = []string{}
		}
		if len(keyFiles) > 0 {
			var keys []string
			for _, f := range keyFiles {
				b, err := os.ReadFile(f)
				if err != nil {
					return err
				}
				for _, line := range strings.Split(string(b), "\n") {
					if line = strings.TrimSpace(line); line != "" && !strings.HasPrefix(line, "#") {
						keys = append(keys, line)
					}
				}
			}
			body["authorizedKeys"] = keys
		}
		return a.change(ctx, http.MethodPut, "/websites/"+w.ID+"/sftp", body)
	}
	return fmt.Errorf("unknown command sftp %s", sub)
}

// sshCommand is the command that opens the SSH shell. It has no -p for port 22.
func sshCommand(user, host string, port int) string {
	if port == 22 {
		return fmt.Sprintf("ssh %s@%s", user, host)
	}
	return fmt.Sprintf("ssh -p %d %s@%s", port, user, host)
}

// customers lists, adds and changes customers (FR-102).
func (a *app) customers(ctx context.Context, sub string, args []string) error {
	switch sub {
	case "list", "ls":
		return a.list(ctx, "/customers", nil, []string{"name", "email", "role", "resellerName", "planId", "suspended", "id"})
	case "create":
		fs := flag.NewFlagSet("create", flag.ContinueOnError)
		name := fs.String("name", "", "the name of the customer")
		email := fs.String("email", "", "the email address")
		plan := fs.String("plan", "", "the plan ID")
		role := fs.String("role", "owner", "owner or reseller. A reseller adds the customer directly below itself")
		// Audit finding B5: the panel sends no email, so it makes the first user here.
		withUser := fs.Bool("with-user", false, "also make a user with the email of the customer")
		if err := fs.Parse(args); err != nil {
			return err
		}
		body := map[string]any{"name": *name, "email": *email, "planId": *plan, "role": *role}
		if *withUser {
			body["createUser"] = true
		}
		var out map[string]any
		if err := a.api.Do(ctx, http.MethodPost, "/customers", nil, body, &out); err != nil {
			return err
		}
		if a.json {
			return a.printJSON(out)
		}
		fmt.Fprintf(a.out, "Added customer %s (%s).\n", cell(out["name"]), cell(out["id"]))
		if user, ok := out["user"].(map[string]any); ok {
			a.temporaryPassword(user)
		} else {
			fmt.Fprintln(a.out, "The customer has no user and cannot sign in. Add one with: cf users create")
		}
		return nil
	case "set":
		if err := need(args, 1, "a customer ID"); err != nil {
			return err
		}
		fs := flag.NewFlagSet("set", flag.ContinueOnError)
		plan := fs.String("plan", "", "a plan ID")
		allowed := fs.String("allowed-plans", "", "the plans that a reseller can give, as plan IDs separated by commas. An empty value removes all")
		suspend := fs.Bool("suspend", false, "suspend the customer. The panel stops its websites.")
		unsuspend := fs.Bool("unsuspend", false, "lift the suspension")
		if err := fs.Parse(args[1:]); err != nil {
			return err
		}
		body := map[string]any{}
		if *plan != "" {
			body["planId"] = *plan
		}
		// An empty --allowed-plans sends an empty list, which removes all allowed plans
		// (docs/resellers.md#plans).
		fs.Visit(func(f *flag.Flag) {
			if f.Name == "allowed-plans" {
				ids := []string{}
				for _, id := range strings.Split(*allowed, ",") {
					if id = strings.TrimSpace(id); id != "" {
						ids = append(ids, id)
					}
				}
				body["allowedPlanIds"] = ids
			}
		})
		if *suspend || *unsuspend {
			if *suspend && *unsuspend {
				return errors.New("give --suspend or --unsuspend, not both")
			}
			body["suspended"] = *suspend
		}
		if len(body) == 0 {
			return errors.New("give --plan, --allowed-plans, --suspend or --unsuspend")
		}
		if err := a.api.Do(ctx, http.MethodPatch, "/customers/"+url.PathEscape(args[0]), nil, body, nil); err != nil {
			return err
		}
		fmt.Fprintln(a.out, "The customer is changed.")
		return nil
	}
	return fmt.Errorf("unknown command customers %s", sub)
}

// temporaryPassword shows the temporary password of a new user or of a reset, one time.
func (a *app) temporaryPassword(user map[string]any) {
	fmt.Fprintf(a.out, "Temporary password for %s: %s\nCopy it now. The panel does not show it again and sends no email. The user sets a new password at the first sign-in.\n", cell(user["email"]), cell(user["temporaryPassword"]))
}

// users lists, adds, resets and deletes the users who can sign in (audit finding B5).
func (a *app) users(ctx context.Context, sub string, args []string) error {
	switch sub {
	case "list", "ls":
		return a.simpleList(ctx, "/users", []string{"name", "email", "role", "customerId", "totpEnabled", "mustChangePassword", "id"})
	case "create":
		fs := flag.NewFlagSet("create", flag.ContinueOnError)
		name := fs.String("name", "", "the name of the user")
		email := fs.String("email", "", "the email address. The user signs in with it.")
		customer := fs.String("customer", "", "the ID of the customer of the user")
		admin := fs.Bool("administrator", false, "make an administrator, who has no customer")
		totp := fs.String("totp", "", "the code from your authenticator app, for a new administrator")
		if err := fs.Parse(args); err != nil {
			return err
		}
		if (*customer == "") != *admin {
			return errors.New("give --customer ID or --administrator")
		}
		// customerId is null for an administrator.
		body := map[string]any{"name": *name, "email": *email, "customerId": nil}
		if *customer != "" {
			body["customerId"] = *customer
		} else if err := a.confirm(body, *totp); err != nil {
			return err
		}
		var out map[string]any
		if err := a.api.Do(ctx, http.MethodPost, "/users", nil, body, &out); err != nil {
			return err
		}
		if a.json {
			return a.printJSON(out)
		}
		fmt.Fprintf(a.out, "Added user %s (%s, ID %s).\n", cell(out["email"]), cell(out["role"]), cell(out["id"]))
		a.temporaryPassword(out)
		return nil
	case "reset-password", "delete", "rm":
		if err := need(args, 1, "the email address or the ID of a user"); err != nil {
			return err
		}
		fs := flag.NewFlagSet(sub, flag.ContinueOnError)
		removeTotp := fs.Bool("remove-totp", false, "also remove TOTP, for a user who lost the authenticator app")
		totp := fs.String("totp", "", "the code from your authenticator app, for a change to an administrator")
		if err := fs.Parse(args[1:]); err != nil {
			return err
		}
		id, administrator, err := a.userRef(ctx, args[0])
		if err != nil {
			return err
		}
		body := map[string]any{}
		if administrator {
			if err := a.confirm(body, *totp); err != nil {
				return err
			}
		}
		if sub != "reset-password" {
			// A request with no values has no body.
			var send any
			if len(body) > 0 {
				send = body
			}
			if err := a.api.Do(ctx, http.MethodDelete, "/users/"+id, nil, send, nil); err != nil {
				return err
			}
			fmt.Fprintln(a.out, "The user is deleted.")
			return nil
		}
		if *removeTotp {
			body["removeTotp"] = true
		}
		var out map[string]any
		if err := a.api.Do(ctx, http.MethodPost, "/users/"+id+"/reset-password", nil, body, &out); err != nil {
			return err
		}
		if a.json {
			return a.printJSON(out)
		}
		fmt.Fprintln(a.out, "The password is reset. The panel signed the user out and deleted the API tokens of the user.")
		a.temporaryPassword(out)
		return nil
	}
	return fmt.Errorf("unknown command users %s", sub)
}

// confirm adds the password of the signed-in user, and the TOTP code when there is one, to the
// body of a change to an administrator. The panel refuses the change with no password (audit
// finding F09). The password comes from CF_PASSWORD or stdin.
func (a *app) confirm(body map[string]any, totp string) error {
	fmt.Fprintln(a.err, "A change to an administrator needs your password, and your TOTP code (--totp) when TOTP is on.")
	password, err := a.password()
	if err != nil {
		return err
	}
	body["password"] = password
	if totp != "" {
		body["totp"] = totp
	}
	return nil
}

// userRef gives the ID of a user from an ID or an email address, and reports whether the user
// is an administrator. A user with an ID that the list does not have is not an administrator
// for this command: the panel gives the error.
func (a *app) userRef(ctx context.Context, ref string) (id string, administrator bool, err error) {
	byEmail := strings.Contains(ref, "@")
	if !byEmail {
		if _, err := strconv.Atoi(ref); err != nil {
			return "", false, fmt.Errorf("%q is not an email address or the ID of a user", ref)
		}
	}
	var out struct {
		Data []struct {
			ID    int    `json:"id"`
			Email string `json:"email"`
			Role  string `json:"role"`
		} `json:"data"`
	}
	if err := a.api.Do(ctx, http.MethodGet, "/users", nil, nil, &out); err != nil {
		return "", false, err
	}
	for _, u := range out.Data {
		if (byEmail && strings.EqualFold(u.Email, ref)) || (!byEmail && strconv.Itoa(u.ID) == ref) {
			return strconv.Itoa(u.ID), u.Role == "administrator", nil
		}
	}
	if byEmail {
		return "", false, fmt.Errorf("there is no user %s", ref)
	}
	return ref, false, nil
}

func (a *app) plans(ctx context.Context, sub string) error {
	switch sub {
	case "features":
		// The switches and the limits that a plan can set. "cf plans list --json" gives the
		// value of each feature of each plan.
		return a.list(ctx, "/plan-features", nil, []string{"key", "kind", "label", "default"})
	case "list", "ls":
		// "databases" is the number of databases of each database server with the plan.
		// "resellerName" is the reseller that made the plan, or "-" for a plan of the provider.
		return a.list(ctx, "/plans", nil, []string{"name", "resellerName", "websites", "mailboxes", "databaseServers", "databases", "dnsZones", "networks", "id"})
	}
	return fmt.Errorf("unknown command plans %s", sub)
}

func (a *app) audit(ctx context.Context, sub string, args []string) error {
	if sub != "list" && sub != "ls" {
		return fmt.Errorf("unknown command audit %s", sub)
	}
	fs := flag.NewFlagSet("list", flag.ContinueOnError)
	limit := limitFlags(fs)
	if err := fs.Parse(args); err != nil {
		return err
	}
	return a.listLimit(ctx, "/audit", nil, []string{"at", "actor", "ip", "action", "target"}, limit())
}

// account changes the password and TOTP of the signed-in user (R-01). The passwords come from
// CF_PASSWORD and CF_NEW_PASSWORD, or from stdin, one on each line.
func (a *app) account(ctx context.Context, sub string, args []string) error {
	fs := flag.NewFlagSet(sub, flag.ContinueOnError)
	code := fs.String("totp", "", "the code from your authenticator app")
	switch sub {
	case "password":
		if err := fs.Parse(args); err != nil {
			return err
		}
		current, err := a.password()
		if err != nil {
			return err
		}
		next, err := a.secret("CF_NEW_PASSWORD", "New password: ")
		if err != nil {
			return err
		}
		body := map[string]any{"currentPassword": current, "password": next, "password_confirmation": next}
		if *code != "" {
			body["totp"] = *code
		}
		if err := a.api.Do(ctx, http.MethodPut, "/me/password", nil, body, nil); err != nil {
			return err
		}
		fmt.Fprintln(a.out, "The password is changed.")
		return nil
	case "totp":
		if err := need(args, 1, "setup, enable or disable"); err != nil {
			return err
		}
		if err := fs.Parse(args[1:]); err != nil {
			return err
		}
		switch args[0] {
		case "setup":
			var out struct{ Secret, URI string }
			if err := a.api.Do(ctx, http.MethodPost, "/me/totp/setup", nil, nil, &out); err != nil {
				return err
			}
			fmt.Fprintf(a.out, "Add this key to your authenticator app:\n  %s\n  %s\nThen run: cf account totp enable --totp CODE\n", out.Secret, out.URI)
			return nil
		case "enable", "disable":
			if *code == "" {
				return errors.New("give --totp CODE")
			}
			password, err := a.password()
			if err != nil {
				return err
			}
			if err := a.api.Do(ctx, http.MethodPost, "/me/totp/"+args[0], nil, map[string]string{"password": password, "code": *code}, nil); err != nil {
				return err
			}
			fmt.Fprintf(a.out, "TOTP is %s.\n", map[string]string{"enable": "on", "disable": "off"}[args[0]])
			return nil
		}
	}
	return fmt.Errorf("unknown command account %s", sub)
}

// panelCertificate shows or changes the TLS certificate of the panel domain.
func (a *app) panelCertificate(ctx context.Context, sub string, args []string) error {
	switch sub {
	case "show", "get":
		var out map[string]any
		if err := a.api.Do(ctx, http.MethodGet, "/panel-certificate", nil, nil, &out); err != nil {
			return err
		}
		if a.json {
			return a.printJSON(out)
		}
		for _, k := range []string{"domain", "method", "state", "expiresAt", "caSha256", "letsEncryptAvailable", "serversWithoutCa"} {
			fmt.Fprintf(a.out, "%-21s %s\n", k+":", cell(out[k]))
		}
		return nil
	case "ca":
		var out struct {
			CACertificate *string `json:"caCertificate"`
		}
		if err := a.api.Do(ctx, http.MethodGet, "/panel-certificate", nil, nil, &out); err != nil {
			return err
		}
		if out.CACertificate == nil {
			return errors.New("the panel has no CA yet")
		}
		fmt.Fprint(a.out, *out.CACertificate)
		return nil
	case "set":
		if err := need(args, 1, "a method: internal or letsencrypt"); err != nil {
			return err
		}
		return a.change(ctx, http.MethodPut, "/panel-certificate", map[string]string{"method": args[0]})
	}
	return fmt.Errorf("unknown command panel-certificate %s", sub)
}

// mailSettings changes the mail settings of the mail server of a server. The values that the user
// does not give stay as they are.
func (a *app) mailSettings(ctx context.Context, s map[string]any, path string, fs *flag.FlagSet, args []string) error {
	mail, _ := s["mail"].(map[string]any)
	current, _ := mail["settings"].(map[string]any)
	if current == nil {
		return errors.New("this server has no mail server. Turn on email first: cf servers mail SERVER --hostname NAME")
	}
	filter := fs.String("spam-filter", "", "true or false: give each new message a spam score")
	spam := fs.Float64("spam-score", 0, "a message with this score or more goes to the junk folder (1 to 50)")
	reject := fs.Float64("reject-score", 0, "refuse a message with this score or more (more than the spam score)")
	noReject := fs.Bool("no-reject", false, "refuse no message for its score")
	scan := fs.String("virus-scan", "", "true or false: scan the mail from the internet for malware, and refuse a message with malware")
	relay := fs.String("relay", "", "send the outgoing mail through this relay, HOST:PORT (port 25, 465, 587 or 2525)")
	user := fs.String("relay-user", "", "the user name for the relay")
	newPassword := fs.Bool("new-relay-password", false, "give a new password for the same user")
	noRelay := fs.Bool("no-relay", false, "send the outgoing mail directly to the mail server of each recipient")
	sends := fs.Int("sends-per-hour", 0, "the emails each UTC hour from all the mailboxes of the server together; each recipient counts as one email; 0 removes the limit")
	if err := fs.Parse(args); err != nil {
		return err
	}
	if fs.NFlag() == 0 {
		return errors.New("give --spam-filter, --spam-score, --reject-score, --no-reject, --virus-scan, --relay, --no-relay or --sends-per-hour")
	}
	// 0 is a value of --sends-per-hour (no limit), so the flag is found by its name.
	sendsGiven := false
	fs.Visit(func(f *flag.Flag) {
		if f.Name == "sends-per-hour" {
			sendsGiven = true
		}
	})
	if *sends < 0 || *sends > 1000000 {
		return errors.New("--sends-per-hour is 0 (no limit) to 1000000")
	}
	if (*reject != 0 && *noReject) || (*relay != "" && *noRelay) || (*user == "" && *newPassword) || (*user != "" && *relay == "") {
		return errors.New("give --reject-score or --no-reject, and --relay (with --relay-user) or --no-relay")
	}
	// The request replaces all the settings, so the body has each current value. The relay has
	// its own rules below.
	body := map[string]any{}
	for _, key := range []string{
		"rejectScore",
		"sendsPerHour",
		"spamFilter",
		"spamScore",
		"virusScan",
	} {
		body[key] = current[key]
	}
	if sendsGiven {
		body["sendsPerHour"] = *sends
	}
	switch *filter {
	case "":
	case "true", "on":
		body["spamFilter"] = true
	case "false", "off":
		body["spamFilter"] = false
	default:
		return errors.New("--spam-filter is true or false")
	}
	switch *scan {
	case "":
	case "true", "on":
		body["virusScan"] = true
	case "false", "off":
		body["virusScan"] = false
	default:
		return errors.New("--virus-scan is true or false")
	}
	if *spam != 0 {
		body["spamScore"] = *spam
	}
	if *reject != 0 {
		body["rejectScore"] = *reject
	} else if *noReject {
		body["rejectScore"] = nil
	}
	old, _ := current["relay"].(map[string]any)
	switch {
	case *noRelay:
		body["relay"] = nil
	case *relay != "":
		host, port, err := net.SplitHostPort(*relay)
		n, perr := strconv.Atoi(port)
		if err != nil || perr != nil {
			return errors.New("give --relay as HOST:PORT, for example smtp.relay.example.net:587")
		}
		r := map[string]any{"host": host, "port": n, "username": nil}
		if *user != "" {
			r["username"] = *user
			// The same user keeps its password, unless the user asks for a new password.
			if *newPassword || old == nil || old["username"] != *user || old["hasPassword"] != true {
				password, err := a.secret("CF_RELAY_PASSWORD", "Password of the relay: ")
				if err != nil {
					return err
				}
				r["password"] = password
			}
		}
		body["relay"] = r
	default:
		if old != nil {
			// The relay stays with its password.
			body["relay"] = map[string]any{"host": old["host"], "port": old["port"], "username": old["username"]}
		} else {
			body["relay"] = nil
		}
	}
	return a.change(ctx, http.MethodPut, path+"/mail/settings", body)
}
