package main

import (
	"context"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"net/http"
	"net/url"
	"os"
	"sort"
	"strings"
	"unicode"
)

// Secret managers (docs/secret-managers.md). An account at HashiCorp Vault or OpenBao, at
// Infisical or at Doppler belongs to one customer. An environment variable of a website, of a
// project or of an environment of a project, and a build secret of a deploy, can get its value
// from a secret in the account: a reference. The panel reads the value each time that it sends
// a job, and keeps no copy. The panel gives the account, the path and the key of a reference,
// never the value, and it never gives a credential.

// secretKind is a kind of secret manager, with its fields.
type secretKind struct {
	ID           string `json:"id"`
	Name         string `json:"name"`
	Address      string `json:"address"`
	FixedAddress bool   `json:"fixedAddress"`
	Credentials  []struct {
		ID       string `json:"id"`
		Label    string `json:"label"`
		Secret   bool   `json:"secret"`
		Optional bool   `json:"optional"`
	} `json:"credentials"`
	Settings []struct {
		ID       string   `json:"id"`
		Label    string   `json:"label"`
		Optional bool     `json:"optional"`
		Options  []string `json:"options"`
		Default  string   `json:"default"`
	} `json:"settings"`
	Path string `json:"path"`
	Key  string `json:"key"`
}

type secretAccounts struct {
	Data  []map[string]any `json:"data"`
	Kinds []secretKind     `json:"kinds"`
}

// secretRef is a variable whose value is in a secret manager: where the value is, not the value.
type secretRef struct {
	Name        string `json:"name"`
	AccountID   string `json:"accountId"`
	AccountName string `json:"accountName"`
	Kind        string `json:"kind"`
	Path        string `json:"path"`
	Key         string `json:"key"`
}

// from gives the location of the value as --from takes it: ACCOUNT:PATH#KEY.
func (r secretRef) from() string {
	account := r.AccountName
	if account == "" {
		account = r.AccountID
	}
	return account + ":" + r.Path + "#" + r.Key
}

// secretRefs reads the references in an answer of the API. The JSON output shows [] for none.
func secretRefs(v any) []secretRef {
	refs := []secretRef{}
	if b, err := json.Marshal(v); err == nil {
		json.Unmarshal(b, &refs)
	}
	if refs == nil {
		refs = []secretRef{}
	}
	return refs
}

// websiteRefs gets the references of a website.
func (a *app) websiteRefs(ctx context.Context, websiteID string) ([]secretRef, error) {
	var out struct {
		Data []secretRef `json:"data"`
	}
	if err := a.api.Do(ctx, http.MethodGet, "/websites/"+url.PathEscape(websiteID)+"/secret-references", nil, nil, &out); err != nil {
		return nil, err
	}
	if out.Data == nil {
		out.Data = []secretRef{}
	}
	return out.Data, nil
}

// splitRefs sorts the names of "unset" in the values to remove and the references to remove.
// The panel removes a reference only through its own route.
func splitRefs(names []string, refs []secretRef) (values, removed map[string]any) {
	isRef := map[string]bool{}
	for _, r := range refs {
		isRef[r.Name] = true
	}
	values, removed = map[string]any{}, map[string]any{}
	for _, name := range names {
		if isRef[name] {
			removed[name] = nil
		} else {
			values[name] = nil
		}
	}
	return values, removed
}

// withRefs gives the names of the values and the names of the references, sorted. A reference
// shows its location.
func withRefs(names []string, refs []secretRef) []string {
	lines := map[string]string{}
	for _, name := range names {
		lines[name] = name
	}
	for _, r := range refs {
		lines[r.Name] = fmt.Sprintf("%s (from the secret manager %s)", r.Name, r.from())
	}
	keys := make([]string, 0, len(lines))
	for name := range lines {
		keys = append(keys, name)
	}
	sort.Strings(keys)
	out := make([]string, 0, len(keys))
	for _, name := range keys {
		out = append(out, lines[name])
	}
	return out
}

// secretSource finds the account, the path and the key in ACCOUNT:PATH#KEY. The name of an
// account and a key can contain ":" and "#", but a path cannot contain "#". Thus cf takes the
// longest ID or name of an account that starts the text (the case of a name does not matter),
// then the path up to the first "#". With a customer ID, cf uses only an account of that
// customer: a reference reads with the credentials of its account, and the panel refuses an
// account of a different customer.
func secretSource(spec string, accounts []map[string]any, customerID string) (map[string]any, string, string, error) {
	var found map[string]any
	size, foreign, twice := 0, "", false
	for _, acc := range accounts {
		owner, _ := acc["customerId"].(string)
		id, _ := acc["id"].(string)
		name, _ := acc["name"].(string)
		for _, ref := range []string{id, name} {
			if ref == "" || len(spec) <= len(ref) || spec[len(ref)] != ':' || !strings.EqualFold(spec[:len(ref)], ref) {
				continue
			}
			if customerID != "" && owner != customerID {
				foreign = ref
				continue
			}
			switch {
			case len(ref) > size:
				found, size, twice = acc, len(ref), false
			case len(ref) == size && acc["id"] != found["id"]:
				twice = true
			}
		}
	}
	if found == nil {
		if foreign != "" {
			return nil, "", "", fmt.Errorf("the secret manager account %s belongs to a different customer. Use an account of the same customer as the website", foreign)
		}
		return nil, "", "", fmt.Errorf(`give the secret as ACCOUNT:PATH#KEY, for example "Acme Vault:shop/production#password". No secret manager account starts %q. Run: cf secret-managers list`, spec)
	}
	if twice {
		return nil, "", "", fmt.Errorf("more than one secret manager account has the name %s. Give the ID of the account in place of the name", spec[:size])
	}
	path, key, ok := strings.Cut(spec[size+1:], "#")
	if !ok || strings.TrimSpace(key) == "" {
		return nil, "", "", fmt.Errorf(`give the key after "#", for example "%s:%s#password"`, spec[:size], path)
	}
	return found, path, key, nil
}

// refChange gives the change that sets one reference: name gets the value of the secret of
// spec (ACCOUNT:PATH#KEY), with an account of the customer.
func (a *app) refChange(ctx context.Context, name, spec, customerID string) (map[string]any, error) {
	all, err := a.loadSecretAccounts(ctx, nil)
	if err != nil {
		return nil, err
	}
	acc, path, key, err := secretSource(spec, all.Data, customerID)
	if err != nil {
		return nil, err
	}
	return map[string]any{"references": map[string]any{name: map[string]any{"accountId": acc["id"], "path": path, "key": key}}}, nil
}

// buildRef sets a reference of a build secret of a deploy, or removes it when spec is empty.
// The next deploy reads the value. A change starts no job.
func (a *app) buildRef(ctx context.Context, websiteID, customerID, name, spec string) error {
	body := map[string]any{"references": map[string]any{name: nil}}
	if spec != "" {
		var err error
		if body, err = a.refChange(ctx, name, spec, customerID); err != nil {
			return err
		}
	}
	return a.api.Do(ctx, http.MethodPatch, "/websites/"+url.PathEscape(websiteID)+"/deploy/secret-references", nil, body, nil)
}

// parseAnywhere parses the flags before, between and after the words, for example in
// "cf env set WEBSITE NAME --from ACCOUNT:PATH#KEY". It gives the words. After "--", each
// argument is a word.
func parseAnywhere(fs *flag.FlagSet, args []string) ([]string, error) {
	var words []string
	for {
		if err := fs.Parse(args); err != nil {
			return nil, err
		}
		rest := fs.Args()
		if n := len(args) - len(rest); n > 0 && args[n-1] == "--" {
			return append(words, rest...), nil
		}
		if len(rest) == 0 {
			return words, nil
		}
		words, args = append(words, rest[0]), rest[1:]
	}
}

func (a *app) loadSecretAccounts(ctx context.Context, q url.Values) (secretAccounts, error) {
	var out secretAccounts
	err := a.api.Do(ctx, http.MethodGet, "/secret-accounts", q, nil, &out)
	return out, err
}

// findSecretAccount finds an account by its ID or by its name.
func (a *app) findSecretAccount(ctx context.Context, ref string) (map[string]any, secretAccounts, error) {
	all, err := a.loadSecretAccounts(ctx, nil)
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
		return nil, all, fmt.Errorf("there is no secret manager account %s. Run: cf secret-managers list", ref)
	case 1:
		return found[0], all, nil
	}
	return nil, all, fmt.Errorf("more than one customer has a secret manager account with the name %s. Give the ID", ref)
}

func findSecretKind(kinds []secretKind, id string) (*secretKind, error) {
	names := make([]string, 0, len(kinds))
	for i, k := range kinds {
		if strings.EqualFold(k.ID, id) {
			return &kinds[i], nil
		}
		names = append(names, k.ID)
	}
	return nil, fmt.Errorf("there is no kind of secret manager %q. The kinds are: %s", id, strings.Join(names, ", "))
}

// credentialEnv is the environment variable for a credential of a kind: the credential roleId
// of the kind vault is CF_VAULT_ROLE_ID. The name of the kind prevents a conflict with
// CF_TOKEN, the API token of cf.
func credentialEnv(kind, id string) string {
	var b strings.Builder
	for _, r := range kind {
		if unicode.IsLetter(r) || unicode.IsDigit(r) {
			b.WriteRune(unicode.ToUpper(r))
		} else {
			b.WriteByte('_')
		}
	}
	return "CF_" + b.String() + "_" + strings.TrimPrefix(secretEnv(id), "CF_")
}

// signInCredentials gives the credentials that the sign-in needs, and the optional
// credentials. For Vault, the setting "auth" selects the token, or the role ID and the secret
// ID of an AppRole. The panel keeps only the credentials of that sign-in.
func signInCredentials(k secretKind, settings map[string]string) (required, optional []string) {
	if k.ID == "vault" {
		if settings["auth"] == "approle" {
			return []string{"roleId", "secretId"}, nil
		}
		return []string{"token"}, nil
	}
	for _, f := range k.Credentials {
		if f.Optional {
			optional = append(optional, f.ID)
		} else {
			required = append(required, f.ID)
		}
	}
	return required, optional
}

// secretCredentials reads the credentials of an account from their environment variables, or
// else from stdin, one line for each credential. A credential is never an argument. In a
// change, cf sends only the credentials that are in the environment, because the panel keeps
// the current value of each credential that it does not get. With none in the environment, cf
// reads each credential of the sign-in from stdin.
func (a *app) secretCredentials(k secretKind, settings map[string]string, change bool) (map[string]string, error) {
	required, optional := signInCredentials(k, settings)
	labels := map[string]string{}
	for _, f := range k.Credentials {
		labels[f.ID] = f.Label
	}
	out := map[string]string{}
	for _, id := range append(append([]string{}, required...), optional...) {
		if v := os.Getenv(credentialEnv(k.ID, id)); v != "" {
			out[id] = v
		}
	}
	if change && len(out) > 0 {
		return out, nil
	}
	for _, id := range required {
		if _, ok := out[id]; ok {
			continue
		}
		label := labels[id]
		if label == "" {
			label = id
		}
		v, err := a.secret(credentialEnv(k.ID, id), label+": ")
		if err != nil {
			return nil, err
		}
		out[id] = v
	}
	return out, nil
}

// sameAddress is true for the same address of an account. The panel keeps the scheme and the
// host in lower case, with no "/" at the end.
func sameAddress(typed, current string) bool {
	return strings.EqualFold(strings.TrimRight(strings.TrimSpace(typed), "/"), current)
}

// secretSettings reads --set SETTING=VALUE. The settings are not secret, for example the mount
// of Vault. cf refuses a credential in --set.
func secretSettings(k secretKind, set []string) (map[string]string, error) {
	credentials := map[string]bool{}
	for _, f := range k.Credentials {
		credentials[f.ID] = true
	}
	known := map[string]bool{}
	names := []string{}
	for _, f := range k.Settings {
		known[f.ID] = true
		names = append(names, f.ID)
	}
	out := map[string]string{}
	for _, kv := range set {
		key, value, ok := strings.Cut(kv, "=")
		switch {
		case !ok:
			return nil, errors.New("give --set SETTING=VALUE")
		case credentials[key]:
			return nil, fmt.Errorf("%s is a credential. Give it in %s or on stdin, not as an argument", key, credentialEnv(k.ID, key))
		case !known[key] && len(names) == 0:
			return nil, fmt.Errorf("%s has no settings", k.Name)
		case !known[key]:
			return nil, fmt.Errorf("%s has no setting %q. Its settings are: %s", k.Name, key, strings.Join(names, ", "))
		}
		out[key] = value
	}
	return out, nil
}

// accountSettings gives the settings of an account in an answer of the API.
func accountSettings(acc map[string]any) map[string]string {
	out := map[string]string{}
	if m, ok := acc["settings"].(map[string]any); ok {
		for k, v := range m {
			if s, ok := v.(string); ok {
				out[k] = s
			}
		}
	}
	return out
}

// noArguments refuses a second word: it can be a credential, and the shell history keeps it.
func noArguments(extra []string) error {
	if len(extra) > 0 {
		return errors.New("a credential is never an argument. Give it in its environment variable or on stdin (cf secret-managers list shows the variables)")
	}
	return nil
}

// printSecretKinds shows the kinds of secret managers with their fields.
func (a *app) printSecretKinds(kinds []secretKind) {
	for _, k := range kinds {
		fmt.Fprintf(a.out, "\nKind %s: %s.\n", k.ID, k.Name)
		switch {
		case k.FixedAddress:
			fmt.Fprintf(a.out, "  Address: always %s.\n", k.Address)
		case k.Address != "":
			fmt.Fprintf(a.out, "  Address: %s if you give no --address.\n", k.Address)
		default:
			fmt.Fprintln(a.out, "  Address: necessary, with --address.")
		}
		for _, f := range k.Credentials {
			fmt.Fprintf(a.out, "  Credential %s: %s. From %s or stdin.\n", f.ID, f.Label, credentialEnv(k.ID, f.ID))
		}
		for _, f := range k.Settings {
			line := fmt.Sprintf("  Setting %s: %s.", f.ID, f.Label)
			if len(f.Options) > 0 {
				line += " " + strings.Join(f.Options, " or ") + "."
			}
			if f.Default != "" {
				line += " Default: " + f.Default + "."
			}
			if f.Optional {
				line += " Optional."
			}
			fmt.Fprintln(a.out, line)
		}
		fmt.Fprintf(a.out, "  Path: %s\n  Key: %s\n", k.Path, k.Key)
	}
}

// secretManagers manages the accounts at secret managers. "cf env set NAME --from" uses them.
func (a *app) secretManagers(ctx context.Context, sub string, args []string) error {
	switch sub {
	case "list", "ls":
		fs := flag.NewFlagSet("list", flag.ContinueOnError)
		customer := fs.String("customer", "", "show the accounts of this customer ID")
		if err := fs.Parse(args); err != nil {
			return err
		}
		q := url.Values{}
		if *customer != "" {
			q.Set("customerId", *customer)
		}
		all, err := a.loadSecretAccounts(ctx, q)
		if err != nil {
			return err
		}
		if a.json {
			return a.printJSON(all)
		}
		if len(all.Data) == 0 {
			fmt.Fprintln(a.out, "There is no secret manager account. Add one: cf secret-managers add NAME --kind KIND")
		} else {
			for _, acc := range all.Data {
				switch {
				case acc["checkError"] != nil:
					acc["check"] = "failed"
				case acc["checkedAt"] != nil:
					acc["check"] = "ok"
				}
			}
			a.table(all.Data, []string{"name", "kind", "address", "variables", "check", "customerId", "id"})
			for _, acc := range all.Data {
				if acc["checkError"] != nil {
					fmt.Fprintf(a.out, "The last check of %s failed: %s\n", cell(acc["name"]), cell(acc["checkError"]))
				}
			}
		}
		a.printSecretKinds(all.Kinds)
		return nil
	case "add":
		fs := flag.NewFlagSet("add", flag.ContinueOnError)
		kind := fs.String("kind", "", "vault (also OpenBao), infisical or doppler")
		address := fs.String("address", "", "the address of the secret manager, for example https://vault.example.com:8200")
		var set multi
		fs.Var(&set, "set", "a setting, as SETTING=VALUE, for example mount=kv. You can give it more than one time.")
		customer := fs.String("customer", "", "the customer ID. With none, it is your customer.")
		words, err := parseAnywhere(fs, args)
		if err != nil {
			return err
		}
		if err := need(words, 1, `a name, for example: cf secret-managers add "Acme Vault" --kind vault --address https://vault.example.com:8200`); err != nil {
			return err
		}
		if err := noArguments(words[1:]); err != nil {
			return err
		}
		if *kind == "" {
			return errors.New("give the kind with --kind vault, --kind infisical or --kind doppler")
		}
		all, err := a.loadSecretAccounts(ctx, nil)
		if err != nil {
			return err
		}
		k, err := findSecretKind(all.Kinds, *kind)
		if err != nil {
			return err
		}
		if k.FixedAddress && *address != "" {
			return fmt.Errorf("%s always uses %s. Do not give --address", k.Name, k.Address)
		}
		settings, err := secretSettings(*k, set)
		if err != nil {
			return err
		}
		credentials, err := a.secretCredentials(*k, settings, false)
		if err != nil {
			return err
		}
		body := map[string]any{"name": words[0], "kind": k.ID, "credentials": credentials}
		if *address != "" {
			body["address"] = *address
		}
		if len(settings) > 0 {
			body["settings"] = settings
		}
		if *customer != "" {
			body["customerId"] = *customer
		}
		var acc map[string]any
		if err := a.api.Do(ctx, http.MethodPost, "/secret-accounts", nil, body, &acc); err != nil {
			return err
		}
		if a.json {
			return a.printJSON(acc)
		}
		fmt.Fprintf(a.out, "Added the secret manager account %s (%s): %s. The panel signed in with it.\n", cell(acc["name"]), k.Name, cell(acc["id"]))
		fmt.Fprintf(a.out, "Give a variable a value from it with: cf env set WEBSITE NAME --from \"%s:PATH#KEY\"\n", cell(acc["name"]))
		return nil
	case "set":
		fs := flag.NewFlagSet("set", flag.ContinueOnError)
		name := fs.String("name", "", "a new name")
		address := fs.String("address", "", "a new address")
		var set multi
		fs.Var(&set, "set", "a setting, as SETTING=VALUE")
		credentials := fs.Bool("credentials", false, "send the credentials again: from their environment variables, or else from stdin")
		words, err := parseAnywhere(fs, args)
		if err != nil {
			return err
		}
		if err := need(words, 1, "a secret manager account"); err != nil {
			return err
		}
		if err := noArguments(words[1:]); err != nil {
			return err
		}
		acc, all, err := a.findSecretAccount(ctx, words[0])
		if err != nil {
			return err
		}
		k, err := findSecretKind(all.Kinds, fmt.Sprint(acc["kind"]))
		if err != nil {
			return err
		}
		body := map[string]any{}
		if given(fs, "name") {
			body["name"] = *name
		}
		if given(fs, "address") {
			if k.FixedAddress {
				return fmt.Errorf("%s always uses %s. Do not give --address", k.Name, k.Address)
			}
			body["address"] = *address
		}
		settings, err := secretSettings(*k, set)
		if err != nil {
			return err
		}
		if len(settings) > 0 {
			body["settings"] = settings
		}
		// A different sign-in needs its credentials. A new address needs all credentials of the
		// sign-in again: the panel does not send the credentials that it keeps to a different
		// host.
		_, auth := settings["auth"]
		moved := given(fs, "address") && !sameAddress(*address, fmt.Sprint(acc["address"]))
		if *credentials || auth || moved {
			current := accountSettings(acc)
			for key, value := range settings {
				current[key] = value
			}
			creds, err := a.secretCredentials(*k, current, !moved)
			if err != nil {
				return err
			}
			body["credentials"] = creds
		}
		if len(body) == 0 {
			return errors.New("give --name, --address, --set or --credentials")
		}
		var out map[string]any
		if err := a.api.Do(ctx, http.MethodPatch, "/secret-accounts/"+url.PathEscape(fmt.Sprint(acc["id"])), nil, body, &out); err != nil {
			return err
		}
		if a.json {
			return a.printJSON(out)
		}
		fmt.Fprintf(a.out, "Changed the secret manager account %s.\n", cell(out["name"]))
		return nil
	case "check":
		if err := need(args, 1, "a secret manager account"); err != nil {
			return err
		}
		acc, _, err := a.findSecretAccount(ctx, args[0])
		if err != nil {
			return err
		}
		var out map[string]any
		if err := a.api.Do(ctx, http.MethodPost, "/secret-accounts/"+url.PathEscape(fmt.Sprint(acc["id"]))+"/check", nil, nil, &out); err != nil {
			return err
		}
		if a.json {
			if err := a.printJSON(out); err != nil {
				return err
			}
		}
		if out["checkError"] != nil {
			return fmt.Errorf("the panel cannot sign in with %s: %s", cell(out["name"]), cell(out["checkError"]))
		}
		if !a.json {
			fmt.Fprintf(a.out, "The panel signed in with %s.\n", cell(out["name"]))
		}
		return nil
	case "remove", "rm":
		if err := need(args, 1, "a secret manager account"); err != nil {
			return err
		}
		acc, _, err := a.findSecretAccount(ctx, args[0])
		if err != nil {
			return err
		}
		if err := a.api.Do(ctx, http.MethodDelete, "/secret-accounts/"+url.PathEscape(fmt.Sprint(acc["id"])), nil, nil, nil); err != nil {
			return err
		}
		fmt.Fprintf(a.out, "Removed the secret manager account %s. The secrets in the secret manager did not change.\n", cell(acc["name"]))
		return nil
	}
	return fmt.Errorf("unknown command secret-managers %s; see cf help", sub)
}
