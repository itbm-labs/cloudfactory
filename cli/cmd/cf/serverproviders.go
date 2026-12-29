package main

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"net/http"
	"net/url"
	"slices"
	"strconv"
	"strings"
	"text/tabwriter"
	"time"
)

// Servers at cloud providers (docs/plugins.md#server-providers). A plugin offers each provider.
// The panel creates a server there with cloud-init user data that installs Cloudfactory and
// joins the panel with a join token for one use. Only an administrator can use these commands.

// serverProvider is a cloud provider of a plugin, for example Hetzner. Its credentials have the
// same type as the credentials of a DNS provider, so that dnsCredentials can read them.
type serverProvider struct {
	PluginID    string `json:"pluginId"`
	PluginName  string `json:"pluginName"`
	ID          string `json:"id"`
	Name        string `json:"name"`
	Credentials []struct {
		ID       string `json:"id"`
		Label    string `json:"label"`
		Secret   bool   `json:"secret"`
		Optional bool   `json:"optional"`
	} `json:"credentials"`
}

type serverProviderAccounts struct {
	Data      []map[string]any `json:"data"`
	Providers []serverProvider `json:"providers"`
}

// serverCatalogue has the choices of an account. The panel keeps only the server types and the
// images that Cloudfactory can use.
type serverCatalogue struct {
	Currency  *string `json:"currency"`
	Locations []struct {
		ID      string  `json:"id"`
		Name    string  `json:"name"`
		Country *string `json:"country"`
	} `json:"locations"`
	ServerTypes []serverType `json:"serverTypes"`
	Images      []struct {
		ID            string   `json:"id"`
		Name          string   `json:"name"`
		OS            string   `json:"os"`
		Architectures []string `json:"architectures"`
	} `json:"images"`
	SSHKeys []struct {
		ID          string  `json:"id"`
		Name        string  `json:"name"`
		Fingerprint *string `json:"fingerprint"`
	} `json:"sshKeys"`
}

type serverType struct {
	ID           string   `json:"id"`
	Name         string   `json:"name"`
	CPUs         int      `json:"cpus"`
	MemoryBytes  float64  `json:"memoryBytes"`
	DiskBytes    float64  `json:"diskBytes"`
	Architecture string   `json:"architecture"`
	Locations    []string `json:"locations"`
	Prices       []struct {
		Location *string  `json:"location"`
		Monthly  float64  `json:"monthly"`
		Hourly   *float64 `json:"hourly"`
	} `json:"prices"`
}

func (a *app) loadServerProviderAccounts(ctx context.Context) (serverProviderAccounts, error) {
	var out serverProviderAccounts
	err := a.api.Do(ctx, http.MethodGet, "/server-provider-accounts", nil, nil, &out)
	return out, err
}

// findServerProviderAccount finds an account by its ID or by its name.
func (a *app) findServerProviderAccount(ctx context.Context, ref string) (map[string]any, serverProviderAccounts, error) {
	all, err := a.loadServerProviderAccounts(ctx)
	if err != nil {
		return nil, all, err
	}
	var found []map[string]any
	for _, acc := range all.Data {
		if acc["id"] == ref {
			return acc, all, nil
		}
		if strings.EqualFold(fmt.Sprint(acc["name"]), ref) {
			found = append(found, acc)
		}
	}
	switch len(found) {
	case 0:
		return nil, all, fmt.Errorf("there is no server provider account %s. Run: cf server-providers list", ref)
	case 1:
		return found[0], all, nil
	}
	return nil, all, fmt.Errorf("more than one server provider account has the name %s. Give the ID", ref)
}

// readCatalogue gets the locations, the server types, the images and the SSH keys of an account.
// The panel keeps the catalogue for 10 minutes. With fresh, the panel asks the plugin again.
func (a *app) readCatalogue(ctx context.Context, accountID string, fresh bool) (serverCatalogue, error) {
	var q url.Values
	if fresh {
		q = url.Values{"fresh": {"1"}}
	}
	var out serverCatalogue
	err := a.api.Do(ctx, http.MethodGet, "/server-provider-accounts/"+url.PathEscape(accountID)+"/catalogue", q, nil, &out)
	return out, err
}

// credentialFields tells how to give each credential of a provider.
func credentialFields(p serverProvider) string {
	fields := []string{}
	for _, f := range p.Credentials {
		switch {
		case f.Secret && f.Optional:
			fields = append(fields, f.ID+" (secret, optional: "+secretEnv(f.ID)+")")
		case f.Secret:
			fields = append(fields, f.ID+" (secret: "+secretEnv(f.ID)+" or stdin)")
		case f.Optional:
			fields = append(fields, f.ID+" (optional)")
		default:
			fields = append(fields, f.ID)
		}
	}
	return strings.Join(fields, ", ")
}

// serverProviders manages the accounts at cloud providers, and shows their catalogues.
func (a *app) serverProviders(ctx context.Context, sub string, args []string) error {
	switch sub {
	case "list", "ls":
		all, err := a.loadServerProviderAccounts(ctx)
		if err != nil {
			return err
		}
		if a.json {
			return a.printJSON(all)
		}
		for _, acc := range all.Data {
			if acc["available"] != true {
				acc["providerName"] = fmt.Sprintf("%v (plugin off)", acc["providerName"])
			}
		}
		switch {
		case len(all.Data) > 0:
			a.table(all.Data, []string{"name", "providerName", "account", "servers", "id"})
		case len(all.Providers) > 0:
			fmt.Fprintln(a.out, "There is no server provider account. Add one with: cf server-providers add PROVIDER NAME")
		}
		if len(all.Providers) == 0 {
			fmt.Fprintln(a.out, "There is no server provider. A plugin, for example the Hetzner Cloud servers plugin, gives one.")
		}
		for _, p := range all.Providers {
			fmt.Fprintf(a.out, "Provider %s: %s, from the plugin %s. Fields: %s.\n", p.ID, p.Name, p.PluginName, credentialFields(p))
		}
		return nil
	case "add":
		if len(args) < 2 {
			return errors.New(`give a provider and a name, for example: cf server-providers add hetzner "Hetzner production"`)
		}
		fs := flag.NewFlagSet("add", flag.ContinueOnError)
		var set multi
		fs.Var(&set, "set", "a field that is not secret, as FIELD=VALUE. You can give it more than one time.")
		plugin := fs.String("plugin", "", "the plugin ID, when two plugins have the provider")
		if err := fs.Parse(args[2:]); err != nil {
			return err
		}
		all, err := a.loadServerProviderAccounts(ctx)
		if err != nil {
			return err
		}
		var provider *serverProvider
		for i, p := range all.Providers {
			if strings.EqualFold(p.ID, args[0]) && (*plugin == "" || p.PluginID == *plugin) {
				if provider != nil {
					return fmt.Errorf("two plugins have the provider %s. Give --plugin ID", p.ID)
				}
				provider = &all.Providers[i]
			}
		}
		if provider == nil {
			return fmt.Errorf("there is no server provider %s. Run: cf server-providers list", args[0])
		}
		credentials, err := a.dnsCredentials(dnsProvider{Name: provider.Name, Credentials: provider.Credentials}, set, false)
		if err != nil {
			return err
		}
		body := map[string]any{"name": args[1], "pluginId": provider.PluginID, "provider": provider.ID, "credentials": credentials}
		var acc map[string]any
		if err := a.api.Do(ctx, http.MethodPost, "/server-provider-accounts", nil, body, &acc); err != nil {
			return err
		}
		if a.json {
			return a.printJSON(acc)
		}
		id := cell(acc["id"])
		fmt.Fprintf(a.out, "Added the server provider account %s (%s): %s.\n", cell(acc["name"]), provider.Name, id)
		fmt.Fprintf(a.out, "See the locations, server types and images with: cf server-providers catalogue %s\n", id)
		fmt.Fprintf(a.out, "Create a server with: cf servers create NAME --account %s --location ID --type ID --image ID\n", id)
		return nil
	case "set":
		if err := need(args, 1, "a server provider account"); err != nil {
			return err
		}
		fs := flag.NewFlagSet("set", flag.ContinueOnError)
		var set multi
		fs.Var(&set, "set", "a field that is not secret, as FIELD=VALUE")
		name := fs.String("name", "", "a new name")
		secrets := fs.Bool("credentials", false, "send the credentials again: the secrets come from their environment variables")
		if err := fs.Parse(args[1:]); err != nil {
			return err
		}
		acc, all, err := a.findServerProviderAccount(ctx, args[0])
		if err != nil {
			return err
		}
		body := map[string]any{}
		if *name != "" {
			body["name"] = *name
		}
		if len(set) > 0 || *secrets {
			var provider *serverProvider
			for i, p := range all.Providers {
				if p.PluginID == acc["pluginId"] && p.ID == acc["provider"] {
					provider = &all.Providers[i]
				}
			}
			if provider == nil {
				return errors.New("the plugin of this server provider account is off")
			}
			credentials, err := a.dnsCredentials(dnsProvider{Name: provider.Name, Credentials: provider.Credentials}, set, true)
			if err != nil {
				return err
			}
			// The panel replaces all the credentials. A field that is not secret and not in --set
			// keeps its current value, for example the project ID when the token changes.
			current, _ := acc["credentials"].(map[string]any)
			for _, f := range provider.Credentials {
				if _, given := credentials[f.ID]; given || f.Secret {
					continue
				}
				if v, ok := current[f.ID].(string); ok && v != "" {
					credentials[f.ID] = v
				}
			}
			body["credentials"] = credentials
		}
		if len(body) == 0 {
			return errors.New("give --name, --set or --credentials")
		}
		var out map[string]any
		if err := a.api.Do(ctx, http.MethodPatch, "/server-provider-accounts/"+url.PathEscape(fmt.Sprint(acc["id"])), nil, body, &out); err != nil {
			return err
		}
		if a.json {
			return a.printJSON(out)
		}
		fmt.Fprintf(a.out, "Changed the server provider account %s.\n", cell(out["name"]))
		return nil
	case "remove", "rm":
		if err := need(args, 1, "a server provider account"); err != nil {
			return err
		}
		acc, _, err := a.findServerProviderAccount(ctx, args[0])
		if err != nil {
			return err
		}
		if err := a.api.Do(ctx, http.MethodDelete, "/server-provider-accounts/"+url.PathEscape(fmt.Sprint(acc["id"])), nil, nil, nil); err != nil {
			return err
		}
		fmt.Fprintf(a.out, "Removed the server provider account %s. The servers at %s did not change.\n", cell(acc["name"]), cell(acc["providerName"]))
		return nil
	case "catalogue":
		if err := need(args, 1, "a server provider account"); err != nil {
			return err
		}
		fs := flag.NewFlagSet("catalogue", flag.ContinueOnError)
		location := fs.String("location", "", "show only the server types of this location")
		fresh := fs.Bool("fresh", false, "ask the provider again. The panel keeps the catalogue for 10 minutes.")
		if err := fs.Parse(args[1:]); err != nil {
			return err
		}
		acc, _, err := a.findServerProviderAccount(ctx, args[0])
		if err != nil {
			return err
		}
		cat, err := a.readCatalogue(ctx, fmt.Sprint(acc["id"]), *fresh)
		if err != nil {
			return err
		}
		if a.json {
			if *location != "" {
				if _, err := cat.location(cell(acc["providerName"]), *location); err != nil {
					return err
				}
				filtered := make([]serverType, 0, len(cat.ServerTypes))
				for _, t := range cat.ServerTypes {
					if slices.Contains(t.Locations, *location) {
						filtered = append(filtered, t)
					}
				}
				cat.ServerTypes = filtered
			}
			return a.printJSON(cat)
		}
		return a.printCatalogue(cat, cell(acc["providerName"]), *location)
	}
	return fmt.Errorf("unknown command server-providers %s", sub)
}

// printCatalogue shows the choices of an account for a new server.
func (a *app) printCatalogue(cat serverCatalogue, provider, location string) error {
	title := "Server types:"
	if location != "" {
		name, err := cat.location(provider, location)
		if err != nil {
			return err
		}
		title = fmt.Sprintf("Server types in %s (%s):", name, location)
	}
	tw := tabwriter.NewWriter(a.out, 0, 4, 2, ' ', 0)
	fmt.Fprintln(tw, "Locations:")
	fmt.Fprintln(tw, "ID\tNAME\tCOUNTRY")
	for _, l := range cat.Locations {
		fmt.Fprintf(tw, "%s\t%s\t%s\n", l.ID, l.Name, orDash(l.Country))
	}
	tw.Flush()

	fmt.Fprintln(a.out, "\n"+title)
	tw = tabwriter.NewWriter(a.out, 0, 4, 2, ' ', 0)
	if location == "" {
		fmt.Fprintln(tw, "ID\tCPUS\tMEMORY\tDISK\tARCHITECTURE\tPRICE\tLOCATIONS")
	} else {
		fmt.Fprintln(tw, "ID\tCPUS\tMEMORY\tDISK\tARCHITECTURE\tPRICE")
	}
	for _, t := range cat.ServerTypes {
		if location != "" && !slices.Contains(t.Locations, location) {
			continue
		}
		line := fmt.Sprintf("%s\t%d\t%s\t%s\t%s\t%s", t.ID, t.CPUs, gigabytes(t.MemoryBytes), gigabytes(t.DiskBytes), t.Architecture, cat.price(t, location))
		if location == "" {
			line += "\t" + strings.Join(t.Locations, ",")
		}
		fmt.Fprintln(tw, line)
	}
	tw.Flush()

	fmt.Fprintln(a.out, "\nImages:")
	tw = tabwriter.NewWriter(a.out, 0, 4, 2, ' ', 0)
	fmt.Fprintln(tw, "ID\tNAME\tARCHITECTURES")
	for _, i := range cat.Images {
		fmt.Fprintf(tw, "%s\t%s\t%s\n", i.ID, i.Name, strings.Join(i.Architectures, ","))
	}
	tw.Flush()

	if len(cat.SSHKeys) == 0 {
		fmt.Fprintf(a.out, "\nSSH keys: none. With no key, use the console of %s to sign in.\n", provider)
	} else {
		fmt.Fprintln(a.out, "\nSSH keys:")
		tw = tabwriter.NewWriter(a.out, 0, 4, 2, ' ', 0)
		fmt.Fprintln(tw, "ID\tNAME\tFINGERPRINT")
		for _, k := range cat.SSHKeys {
			fmt.Fprintf(tw, "%s\t%s\t%s\n", k.ID, k.Name, orDash(k.Fingerprint))
		}
		tw.Flush()
	}
	fmt.Fprintf(a.out, "\nThe prices are for the server type. %s can charge more, for example for the IPv4 address.\n", provider)
	return nil
}

// location gives the name of a location of the catalogue.
func (c serverCatalogue) location(provider, id string) (string, error) {
	ids := []string{}
	for _, l := range c.Locations {
		if l.ID == id {
			return l.Name, nil
		}
		ids = append(ids, l.ID)
	}
	return "", fmt.Errorf("%s has no location %q. Give one of: %s", provider, id, strings.Join(ids, ", "))
}

// price gives the monthly price of a server type, for example "6.80 EUR a month". With a
// location, it is the price in that location. With none, it is the lowest price.
func (c serverCatalogue) price(t serverType, location string) string {
	var prices []float64
	for _, p := range t.Prices {
		switch {
		case location == "":
			prices = append(prices, p.Monthly)
		case p.Location != nil && *p.Location == location:
			// The price of the location comes before a price for all locations.
			prices = append([]float64{p.Monthly}, prices...)
		case p.Location == nil:
			prices = append(prices, p.Monthly)
		}
	}
	if len(prices) == 0 {
		return "-"
	}
	value := prices[0]
	if location == "" {
		value = slices.Min(prices)
	}
	text := strconv.FormatFloat(value, 'f', 2, 64)
	if c.Currency != nil {
		text += " " + *c.Currency
	}
	text += " a month"
	if location == "" && slices.Max(prices) != value {
		text = "from " + text
	}
	return text
}

// orDash gives the text, or "-" when there is none.
func orDash(text *string) string {
	if text == nil {
		return "-"
	}
	return cell(*text)
}

// gigabytes gives a size of the catalogue, where a GB is 1024³ bytes. 0 is not known.
func gigabytes(b float64) string {
	if b <= 0 {
		return "-"
	}
	gb := b / (1 << 30)
	if gb == float64(int64(gb)) {
		return fmt.Sprintf("%d GB", int64(gb))
	}
	return fmt.Sprintf("%.1f GB", gb)
}

// choose checks the choices of a new server against the catalogue, and gives the IDs of the SSH
// keys. An SSH key can be its ID or its name. Each error names the valid choices.
func (c serverCatalogue) choose(provider, location, typ, image string, keys []string) ([]string, error) {
	locationName, err := c.location(provider, location)
	if err != nil {
		return nil, err
	}
	var chosen *serverType
	offered := []string{}
	for i, t := range c.ServerTypes {
		if !slices.Contains(t.Locations, location) {
			continue
		}
		offered = append(offered, t.ID)
		if t.ID == typ {
			chosen = &c.ServerTypes[i]
		}
	}
	if chosen == nil {
		if len(offered) == 0 {
			return nil, fmt.Errorf("%s offers no server type for Cloudfactory in %s. Select a different location", provider, locationName)
		}
		return nil, fmt.Errorf("%s has no server type %q in %s. Give one of: %s", provider, typ, locationName, strings.Join(offered, ", "))
	}
	images := []string{}
	found := false
	for _, i := range c.Images {
		if !slices.Contains(i.Architectures, chosen.Architecture) {
			continue
		}
		images = append(images, i.ID)
		found = found || i.ID == image
	}
	if !found {
		if len(images) == 0 {
			return nil, fmt.Errorf("%s has no Debian 13 or Ubuntu 26.04 LTS image for the server type %s. Select a different server type", provider, chosen.ID)
		}
		return nil, fmt.Errorf("%s has no image %q for the server type %s (%s). Give one of: %s", provider, image, chosen.ID, chosen.Architecture, strings.Join(images, ", "))
	}
	ids := []string{}
	for _, k := range keys {
		id := ""
		for _, key := range c.SSHKeys {
			if key.ID == k {
				id = key.ID
				break
			}
			if id == "" && key.Name == k {
				id = key.ID
			}
		}
		if id == "" {
			if len(c.SSHKeys) == 0 {
				return nil, fmt.Errorf("%s has no SSH keys in this account. Add a key in the console of %s, or create the server with no key", provider, provider)
			}
			known := []string{}
			for _, key := range c.SSHKeys {
				known = append(known, fmt.Sprintf("%s (%s)", key.ID, key.Name))
			}
			return nil, fmt.Errorf("%s has no SSH key %q. Give the ID or the name of one of: %s", provider, k, strings.Join(known, ", "))
		}
		if !slices.Contains(ids, id) {
			ids = append(ids, id)
		}
	}
	return ids, nil
}

func (a *app) loadProviderServers(ctx context.Context) ([]map[string]any, error) {
	var out struct {
		Data []map[string]any `json:"data"`
	}
	err := a.api.Do(ctx, http.MethodGet, "/provider-servers", nil, nil, &out)
	return out.Data, err
}

// providerServers creates a server at a cloud provider, lists the new servers that did not join
// yet, and cancels one.
func (a *app) providerServers(ctx context.Context, sub string, args []string) error {
	switch sub {
	case "create":
		if len(args) == 0 || strings.HasPrefix(args[0], "-") {
			return errors.New("give a name for the new server, for example: cf servers create web-04 --account ACCOUNT --location ID --type ID --image ID")
		}
		name := args[0]
		fs := flag.NewFlagSet("create", flag.ContinueOnError)
		account := fs.String("account", "", "the server provider account, by name or ID")
		location := fs.String("location", "", "the ID of a location of the provider")
		typ := fs.String("type", "", "the ID of a server type")
		image := fs.String("image", "", "the ID of a Debian 13 or Ubuntu 26.04 LTS image")
		roles := fs.String("roles", "web", "the roles of the server, for example web,database")
		group := fs.String("group", "", "the server group of the new server, by name or ID")
		var keys multi
		fs.Var(&keys, "ssh-key", "an SSH key of the account, by ID or name, that can sign in as root. You can give it more than one time.")
		wait := fs.Bool("wait", false, "wait until the server joins the panel")
		if err := fs.Parse(args[1:]); err != nil {
			return err
		}
		if *account == "" || *location == "" || *typ == "" || *image == "" {
			return errors.New("give --account, --location, --type and --image. See the choices with: cf server-providers catalogue ACCOUNT")
		}
		acc, _, err := a.findServerProviderAccount(ctx, *account)
		if err != nil {
			return err
		}
		provider := cell(acc["providerName"])
		// The catalogue first: the panel keeps it, so that the request that creates the server
		// does not also wait for the catalogue. The choices are checked before the provider
		// charges for a server.
		cat, err := a.readCatalogue(ctx, fmt.Sprint(acc["id"]), false)
		if err != nil {
			return err
		}
		sshKeys, err := cat.choose(provider, *location, *typ, *image, keys)
		if err != nil {
			return err
		}
		body := map[string]any{
			"accountId":  acc["id"],
			"name":       name,
			"location":   *location,
			"serverType": *typ,
			"image":      *image,
			"roles":      strings.Split(*roles, ","),
		}
		if *group != "" {
			g, err := a.findServerGroup(ctx, *group)
			if err != nil {
				return err
			}
			body["serverGroupId"] = g.ID
		}
		if len(sshKeys) > 0 {
			body["sshKeys"] = sshKeys
		}
		var row map[string]any
		if err := a.api.Do(ctx, http.MethodPost, "/provider-servers", nil, body, &row); err != nil {
			return err
		}
		if !a.json {
			fmt.Fprintf(a.out, "%s makes the server %s. It installs Cloudfactory and joins the panel. See the state with: cf servers creating\n", provider, cell(row["name"]))
			fmt.Fprintf(a.out, "%s charges for the server from now, also when it does not join.\n", provider)
			if row["error"] != nil {
				fmt.Fprintf(a.out, "Warning: %s\n", cell(row["error"]))
			}
		}
		if !*wait {
			if a.json {
				return a.printJSON(row)
			}
			return nil
		}
		return a.waitForJoin(ctx, row)
	case "creating":
		rows, err := a.loadProviderServers(ctx)
		if err != nil {
			return err
		}
		waiting := []map[string]any{}
		failed := false
		for _, r := range rows {
			if r["state"] == "joined" {
				continue
			}
			waiting = append(waiting, r)
		}
		if a.json {
			return a.printJSON(waiting)
		}
		if len(waiting) == 0 {
			fmt.Fprintln(a.out, "No new server at a provider waits to join the panel. To create one: cf servers create NAME --account ACCOUNT --location ID --type ID --image ID")
			return nil
		}
		for _, r := range waiting {
			if r["state"] == "failed" {
				r["state"], failed = "did not join", true
			} else {
				r["state"] = "creating"
			}
		}
		a.table(waiting, []string{"name", "providerName", "locationName", "serverTypeName", "state", "error", "consoleUrl", "id"})
		if failed {
			fmt.Fprintln(a.out, "A server that did not join still runs at its provider, and the provider charges for it. Delete it with: cf servers cancel NAME")
		}
		return nil
	case "cancel":
		if len(args) == 0 || strings.HasPrefix(args[0], "-") {
			return errors.New("give the new server, for example: cf servers cancel web-04")
		}
		fs := flag.NewFlagSet("cancel", flag.ContinueOnError)
		keep := fs.Bool("keep-at-provider", false, "only remove the server from the panel. It continues to run at the provider, and the provider continues to charge for it.")
		if err := fs.Parse(args[1:]); err != nil {
			return err
		}
		rows, err := a.loadProviderServers(ctx)
		if err != nil {
			return err
		}
		var row, joined map[string]any
		for _, r := range rows {
			if r["id"] != args[0] && r["name"] != args[0] {
				continue
			}
			if r["state"] == "joined" {
				joined = r
			} else if row == nil {
				row = r
			}
		}
		if row == nil {
			if joined != nil {
				return fmt.Errorf("%s joined the panel. Remove it with: cf servers remove %s --at-provider", cell(joined["name"]), cell(joined["name"]))
			}
			return fmt.Errorf("there is no new server %s at a provider. See: cf servers creating", args[0])
		}
		name, provider := cell(row["name"]), cell(row["providerName"])
		if !*keep && row["available"] != true {
			return fmt.Errorf("the plugin of the account %s is off, so the panel cannot delete %s at %s. Turn the plugin on, or give --keep-at-provider and delete the server in the console of %s", cell(row["accountName"]), name, provider, provider)
		}
		var q url.Values
		if !*keep {
			q = url.Values{"atProvider": {"1"}}
		}
		if err := a.api.Do(ctx, http.MethodDelete, "/provider-servers/"+url.PathEscape(fmt.Sprint(row["id"])), q, nil, nil); err != nil {
			return err
		}
		if *keep {
			fmt.Fprintf(a.out, "Removed %s from the panel. The server continues to run at %s.\n", name, provider)
		} else {
			fmt.Fprintf(a.out, "Deleted the server %s at %s, and removed it from the panel.\n", name, provider)
		}
		return nil
	}
	return fmt.Errorf("unknown command servers %s", sub)
}

// waitForJoin asks the panel every 10 seconds for a new server until it joins or fails. The
// panel fails a server that does not join in 60 minutes.
func (a *app) waitForJoin(ctx context.Context, row map[string]any) error {
	id, name := fmt.Sprint(row["id"]), cell(row["name"])
	deadline := time.Now().Add(65 * time.Minute)
	last := ""
	for {
		switch row["state"] {
		case "joined":
			if a.json {
				return a.printJSON(row)
			}
			fmt.Fprintf(a.out, "%s joined the panel.\n", name)
			return nil
		case "failed":
			if a.json {
				a.printJSON(row)
			} else if row["consoleUrl"] != nil {
				fmt.Fprintf(a.out, "Open the console of %s: %s\n", cell(row["providerName"]), cell(row["consoleUrl"]))
			}
			return fmt.Errorf("%s did not join the panel. %s", name, cell(row["error"]))
		}
		if !a.json {
			if text := creatingText(row); text != last {
				fmt.Fprintln(a.out, text)
				last = text
			}
		}
		if time.Now().After(deadline) {
			return fmt.Errorf("%s did not join the panel in 65 minutes. See: cf servers creating", name)
		}
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-time.After(10 * a.poll):
		}
		rows, err := a.loadProviderServers(ctx)
		if err != nil {
			return err
		}
		row = nil
		for _, r := range rows {
			if r["id"] == id {
				row = r
			}
		}
		if row == nil {
			return fmt.Errorf("somebody removed the new server %s from the panel", name)
		}
	}
}

// creatingText tells what happens to a new server that waits to join.
func creatingText(row map[string]any) string {
	provider := cell(row["providerName"])
	text := provider + " makes the server."
	if row["providerId"] != nil {
		switch row["providerState"] {
		case "starting":
			text = "The server starts."
		case "running":
			text = "The server installs Cloudfactory."
		case "off":
			text = "The server is off at " + provider + "."
		default:
			text = "The panel waits for the server."
		}
	}
	if row["error"] != nil {
		text += " " + cell(row["error"])
	}
	return text
}
