package main

import (
	"context"
	"flag"
	"fmt"
	"net/http"
	"net/url"
	"strconv"
	"strings"
	"unicode"

	"github.com/itbm/cloudfactory/cli/internal/client"
)

// registryPasswordEnv is the environment variable of the password or the token of a private
// registry. With no value, cf reads one line from stdin.
const registryPasswordEnv = "CF_REGISTRY_PASSWORD"

// findContainerImage gets a container image of a customer by its ID or by its name. A name
// that more than one image has is an error.
func (a *app) findContainerImage(ctx context.Context, ref string) (map[string]any, error) {
	rows, err := client.All[map[string]any](ctx, a.api, "/container-images", nil)
	if err != nil {
		return nil, err
	}
	var found []map[string]any
	for _, i := range rows {
		if i["id"] == ref {
			return i, nil
		}
		if strings.EqualFold(fmt.Sprint(i["name"]), ref) {
			found = append(found, i)
		}
	}
	switch len(found) {
	case 0:
		return nil, fmt.Errorf("there is no container image %s", ref)
	case 1:
		return found[0], nil
	}
	return nil, fmt.Errorf("more than one container image has the name %s. Use the ID: cf container-images list", ref)
}

// shortDigest gives the first 12 digits of a digest, as Podman shows it.
func shortDigest(digest string) string {
	d := strings.TrimPrefix(digest, "sha256:")
	return d[:min(12, len(d))]
}

// commandLine writes the arguments of a start command as one line. An argument that is empty,
// or has a space, a quote or a character that the terminal cannot show, gets double quotes and
// the escapes of Go. Then each argument has one meaning.
func commandLine(args []string) string {
	out := make([]string, len(args))
	for n, arg := range args {
		out[n] = arg
		if arg == "" || strings.IndexFunc(arg, func(r rune) bool { return unicode.IsSpace(r) || r == '"' || r == '\'' || !strconv.IsPrint(r) }) >= 0 {
			out[n] = strconv.Quote(arg)
		}
	}
	return strings.Join(out, " ")
}

// printContainerImage shows an image. The API never gives the password.
func (a *app) printContainerImage(i map[string]any) error {
	if a.json {
		return a.printJSON(i)
	}
	signIn := "none (a public image)"
	if i["registryUsername"] != nil {
		signIn = "user " + cell(i["registryUsername"])
	}
	command := "the command of the image"
	if args := ids(i["command"]); len(args) > 0 {
		command = commandLine(args)
	}
	fmt.Fprintf(a.out, "Name:          %s\nID:            %s\nCustomer:      %s\nImage:         %s:%s\nDigest:        %s\nPort:          %s\nCommand:       %s\nSign-in:       %s\nWebsites:      %s\n",
		cell(i["name"]), cell(i["id"]), cell(i["customerName"]), cell(i["reference"]), cell(i["tag"]), cell(i["digest"]), cell(i["containerPort"]), command, signIn, cell(i["websites"]))
	return nil
}

// runFlags adds the flags of the port, the start command and the sign-in of an image.
func runFlags(fs *flag.FlagSet) (port *int, command *multi, user *string) {
	command = new(multi)
	port = fs.Int("port", 0, "the HTTP port in the container. The default is 8080.")
	fs.Var(command, "arg", "one argument of the start command. Give it one time for each argument.")
	user = fs.String("user", "", "the user name for a private registry. cf reads the password from "+registryPasswordEnv+" or stdin.")
	return port, command, user
}

// containerImages manages the container images of the customers (docs/container-images.md).
// The panel pins each image to the digest of its tag. A website of the customer runs the image
// in the gVisor sandbox.
func (a *app) containerImages(ctx context.Context, sub string, args []string) error {
	switch sub {
	case "list", "ls":
		fs := flag.NewFlagSet("list", flag.ContinueOnError)
		customer := fs.String("customer", "", "show the images of this customer ID")
		if err := fs.Parse(args); err != nil {
			return err
		}
		q := url.Values{}
		if *customer != "" {
			q.Set("customerId", *customer)
		}
		rows, err := client.All[map[string]any](ctx, a.api, "/container-images", q)
		if err != nil {
			return err
		}
		if a.json {
			return a.printJSON(rows)
		}
		for _, i := range rows {
			i["image"] = fmt.Sprintf("%s:%s", cell(i["reference"]), cell(i["tag"]))
			i["digest"] = shortDigest(cell(i["digest"]))
		}
		a.table(rows, []string{"name", "image", "digest", "containerPort", "websites", "customerName", "id"})
		return nil
	case "add":
		if err := need(args, 1, "a name"); err != nil {
			return err
		}
		fs := flag.NewFlagSet("add", flag.ContinueOnError)
		reference := fs.String("image", "", `the image with its registry and no tag, for example "ghcr.io/acme/shop"`)
		tag := fs.String("tag", "latest", "the tag. The panel pins its digest.")
		customer := fs.String("customer", "", "the customer ID. With none, it is your customer.")
		port, command, user := runFlags(fs)
		if err := fs.Parse(args[1:]); err != nil {
			return err
		}
		if *reference == "" {
			return fmt.Errorf("give --image, for example --image ghcr.io/acme/shop")
		}
		body := map[string]any{"name": args[0], "reference": *reference, "tag": *tag}
		if *customer != "" {
			body["customerId"] = *customer
		}
		if *port > 0 {
			body["containerPort"] = *port
		}
		if len(*command) > 0 {
			body["command"] = []string(*command)
		}
		if *user != "" {
			password, err := a.secret(registryPasswordEnv, "Password or token of the registry: ")
			if err != nil {
				return err
			}
			body["registryUsername"], body["registryPassword"] = *user, password
		}
		var out map[string]any
		if err := a.api.Do(ctx, http.MethodPost, "/container-images", nil, body, &out); err != nil {
			return err
		}
		return a.printContainerImage(out)
	}
	if err := need(args, 1, "a container image"); err != nil {
		return err
	}
	image, err := a.findContainerImage(ctx, args[0])
	if err != nil {
		return err
	}
	path := fmt.Sprintf("/container-images/%v", image["id"])
	body := map[string]any{}
	switch sub {
	case "get":
		return a.printContainerImage(image)
	case "update":
		// The same tag again: the panel gets the digest from the registry again.
		fs := flag.NewFlagSet("update", flag.ContinueOnError)
		tag := fs.String("tag", fmt.Sprint(image["tag"]), "a different tag")
		if err := fs.Parse(args[1:]); err != nil {
			return err
		}
		body["tag"] = *tag
	case "set":
		fs := flag.NewFlagSet("set", flag.ContinueOnError)
		name := fs.String("name", "", "a new name")
		port, command, user := runFlags(fs)
		noCommand := fs.Bool("no-command", false, "use the command of the image")
		noSignIn := fs.Bool("no-sign-in", false, "remove the sign-in: the image is public")
		password := fs.Bool("password", false, "a new password or token for the same user, from "+registryPasswordEnv+" or stdin")
		if err := fs.Parse(args[1:]); err != nil {
			return err
		}
		if *name != "" {
			body["name"] = *name
		}
		if *port > 0 {
			body["containerPort"] = *port
		}
		if len(*command) > 0 {
			body["command"] = []string(*command)
		} else if *noCommand {
			body["command"] = nil
		}
		switch {
		case *noSignIn:
			body["registryUsername"] = nil
		case *user != "" || *password:
			secret, err := a.secret(registryPasswordEnv, "Password or token of the registry: ")
			if err != nil {
				return err
			}
			if *user != "" {
				body["registryUsername"] = *user
			}
			body["registryPassword"] = secret
		}
		if len(body) == 0 {
			return fmt.Errorf("give a change, for example --port 3000")
		}
	case "scan":
		return a.startImageScan(ctx, path+"/scan", cell(image["name"]), "cf container-images vulnerabilities "+cell(image["id"]))
	case "vulnerabilities", "vulns":
		return a.showImageScan(ctx, image["imageScan"])
	case "remove", "delete":
		if err := a.api.Do(ctx, http.MethodDelete, path, nil, nil, nil); err != nil {
			return err
		}
		fmt.Fprintf(a.out, "The container image %s is removed. The registry keeps the image.\n", cell(image["name"]))
		return nil
	default:
		return fmt.Errorf("unknown command container-images %s", sub)
	}
	var out struct {
		Image map[string]any `json:"image"`
		Jobs  []any          `json:"jobs"`
	}
	if err := a.api.Do(ctx, http.MethodPatch, path, nil, body, &out); err != nil {
		return err
	}
	// The answer of the API has the jobs that take the change to the websites.
	if a.json {
		return a.printJSON(out)
	}
	switch {
	case sub == "update" && out.Image["digest"] == image["digest"]:
		fmt.Fprintf(a.out, "The tag %s has no new digest.\n", cell(out.Image["tag"]))
		// Websites that run an older version of the image get the current version again.
		switch n := len(out.Jobs); {
		case n == 1:
			fmt.Fprintln(a.out, "1 website that runs an older version gets the current version now. See cf jobs list.")
		case n > 1:
			fmt.Fprintf(a.out, "%d websites that run an older version get the current version now. See cf jobs list.\n", n)
		}
	case len(out.Jobs) == 1:
		fmt.Fprintln(a.out, "1 website gets the change now. See cf jobs list.")
	case len(out.Jobs) > 1:
		fmt.Fprintf(a.out, "%d websites get the change now. See cf jobs list.\n", len(out.Jobs))
	}
	return a.printContainerImage(out.Image)
}
