package main

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"net/http"
	"slices"
	"strings"
)

// The maintenance mode of a website in the edge proxy (docs/edge.md). The edge proxy gives the
// maintenance page with the status 503 to each visitor. The allowed addresses see the website.

type maintenanceState struct {
	Enabled bool     `json:"enabled"`
	Allow   []string `json:"allow"`
	Message *string  `json:"message"`
	Since   *string  `json:"since"`
}

func (a *app) maintenance(ctx context.Context, sub string, args []string) error {
	if err := need(args, 1, "a website"); err != nil {
		return err
	}
	w, err := a.api.FindWebsite(ctx, args[0])
	if err != nil {
		return err
	}
	base := "/websites/" + w.ID + "/maintenance"
	var state struct {
		Maintenance maintenanceState `json:"maintenance"`
		YourAddress string           `json:"yourAddress"`
	}
	read := func() error { return a.api.Do(ctx, http.MethodGet, base, nil, nil, &state) }
	switch sub {
	case "show", "get":
		if err := read(); err != nil {
			return err
		}
		if a.json {
			return a.printJSON(state.Maintenance)
		}
		a.printMaintenance(state.Maintenance)
		return nil
	case "on":
		fs := flag.NewFlagSet("on", flag.ContinueOnError)
		me := fs.Bool("allow-me", false, "allow the IP address that the panel sees for this computer")
		message := fs.String("message", "", "the message of this website on the page; the default is the message of the brand")
		var allow multi
		fs.Var(&allow, "allow", "an address or a range that sees the website, for example 203.0.113.0/24; give the option one time for each address")
		if err := fs.Parse(args[1:]); err != nil {
			return err
		}
		body := map[string]any{"enabled": true}
		if len(allow) > 0 || *me {
			if err := read(); err != nil {
				return err
			}
			body["allow"] = addresses(state.Maintenance.Allow, allow, nil, *me, state.YourAddress)
		}
		if *message != "" {
			body["message"] = *message
		}
		return a.change(ctx, http.MethodPatch, base, body)
	case "off":
		return a.change(ctx, http.MethodPatch, base, map[string]any{"enabled": false})
	case "allow":
		fs := flag.NewFlagSet("allow", flag.ContinueOnError)
		me := fs.Bool("me", false, "add the IP address that the panel sees for this computer")
		none := fs.Bool("none", false, "remove all addresses")
		var add, remove multi
		fs.Var(&add, "add", "an address or a range to add, for example 203.0.113.7")
		fs.Var(&remove, "remove", "an address or a range to remove")
		if err := fs.Parse(args[1:]); err != nil {
			return err
		}
		if len(add)+len(remove) == 0 && !*me && !*none {
			return errors.New("give --add, --remove, --me or --none")
		}
		if err := read(); err != nil {
			return err
		}
		list := state.Maintenance.Allow
		if *none {
			list = nil
		}
		return a.change(ctx, http.MethodPatch, base, map[string]any{"allow": addresses(list, add, remove, *me, state.YourAddress)})
	case "message":
		fs := flag.NewFlagSet("message", flag.ContinueOnError)
		brand := fs.Bool("brand", false, "use the message of the brand")
		if err := fs.Parse(args[1:]); err != nil {
			return err
		}
		text := strings.Join(fs.Args(), " ")
		if (text == "") == !*brand {
			return errors.New(`give the message, for example cf maintenance message WEBSITE "Back at 14:00.", or --brand`)
		}
		if *brand {
			return a.change(ctx, http.MethodPatch, base, map[string]any{"message": nil})
		}
		return a.change(ctx, http.MethodPatch, base, map[string]any{"message": text})
	}
	return fmt.Errorf("unknown command maintenance %q; use show, on, off, allow or message", sub)
}

// addresses is the new list of allowed addresses: the list, with the added addresses and with
// no removed address. The panel removes the addresses that are in the list two times.
func addresses(list, add, remove []string, me bool, mine string) []string {
	out := append(slices.Clone(list), add...)
	if me && mine != "" {
		out = append(out, mine)
	}
	return nonNil(slices.DeleteFunc(out, func(v string) bool { return slices.Contains(remove, v) }))
}

func (a *app) printMaintenance(m maintenanceState) {
	state := "off"
	if m.Enabled {
		state = "on"
		if m.Since != nil {
			state += " since " + *m.Since
		}
	}
	fmt.Fprintf(a.out, "Maintenance mode: %s\n", state)
	if len(m.Allow) == 0 {
		fmt.Fprintln(a.out, "Allowed addresses: none")
	} else {
		fmt.Fprintf(a.out, "Allowed addresses: %s\n", strings.Join(m.Allow, ", "))
	}
	if m.Message == nil {
		fmt.Fprintln(a.out, "Message: the message of the brand")
	} else {
		fmt.Fprintf(a.out, "Message: %s\n", *m.Message)
	}
}
