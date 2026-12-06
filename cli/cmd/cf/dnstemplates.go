package main

import (
	"context"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"io"
	"net/http"
	"os"
	"strings"
)

// dnsTemplate is the DNS template of a brand: the records that the panel adds to each new DNS
// zone (docs/dns.md#zone-templates).
type dnsTemplate struct {
	Records   []map[string]any `json:"records"`
	Variables struct {
		MailHost *string `json:"mailHost"`
	} `json:"variables"`
	FallbackRecords *int    `json:"fallbackRecords"`
	UpdatedAt       *string `json:"updatedAt"`
}

// dnsTemplateResult is the part of the answer to "cf dns create" that tells which records of the
// template the new zone got, and which records it did not get.
type dnsTemplateResult struct {
	Added   []map[string]any `json:"added"`
	Skipped []struct {
		Line   int    `json:"line"`
		Text   string `json:"text"`
		Reason string `json:"reason"`
	} `json:"skipped"`
}

// dnsTemplateCommand shows or sets a DNS template. An administrator has the default template of
// the panel. A reseller has the template of its brand.
func (a *app) dnsTemplateCommand(ctx context.Context, args []string) error {
	fs := flag.NewFlagSet("template", flag.ContinueOnError)
	def := fs.Bool("default", false, "the default template of the panel (administrators only)")
	file := fs.String("file", "", `set the template to the records of this JSON file. "-" reads the standard input.`)
	if err := fs.Parse(args); err != nil {
		return err
	}
	if fs.NArg() > 0 {
		return fmt.Errorf("unknown argument %q", fs.Arg(0))
	}
	path := "/brand/dns-template"
	if *def {
		path = "/brand/default/dns-template"
	} else {
		var me struct {
			Role string `json:"role"`
		}
		if err := a.api.Do(ctx, http.MethodGet, "/me", nil, nil, &me); err != nil {
			return err
		}
		if me.Role == "administrator" {
			path = "/brand/default/dns-template"
		}
	}
	var out dnsTemplate
	if *file == "" {
		if err := a.api.Do(ctx, http.MethodGet, path, nil, nil, &out); err != nil {
			return err
		}
	} else {
		records, err := readTemplateFile(*file)
		if err != nil {
			return err
		}
		if err := a.api.Do(ctx, http.MethodPut, path, nil, map[string]any{"records": records}, &out); err != nil {
			return err
		}
	}
	if a.json {
		return a.printJSON(out)
	}
	a.printTemplate(out)
	return nil
}

// readTemplateFile reads the records of a template: a JSON list of records, or an object with
// the list in "records", for example the output of "cf dns template --json".
func readTemplateFile(path string) ([]any, error) {
	var b []byte
	var err error
	if path == "-" {
		b, err = io.ReadAll(os.Stdin)
	} else {
		b, err = os.ReadFile(path)
	}
	if err != nil {
		return nil, err
	}
	var v any
	if err := json.Unmarshal(b, &v); err != nil {
		return nil, fmt.Errorf("%s is not valid JSON: %w", path, err)
	}
	if o, ok := v.(map[string]any); ok {
		v = o["records"]
	}
	records, ok := v.([]any)
	if !ok {
		return nil, errors.New(`give a JSON list of records, or an object with the list in "records"`)
	}
	return records, nil
}

func (a *app) printTemplate(t dnsTemplate) {
	if len(t.Records) == 0 {
		fmt.Fprintln(a.out, "The template has no records.")
		if t.FallbackRecords != nil && *t.FallbackRecords > 0 {
			fmt.Fprintf(a.out, "New zones get the %s of the template of your provider.\n", plural(*t.FallbackRecords, "record", "records"))
		}
	} else {
		a.table(t.Records, []string{"name", "type", "value", "priority", "ttl", "proxied"})
	}
	mailHost := "no value"
	if t.Variables.MailHost != nil {
		mailHost = *t.Variables.MailHost
	}
	fmt.Fprintln(a.out, "Variables: {domain}, {ipv4}, {ipv6} and {mailHost} (now "+mailHost+").")
}

// printTemplateResult prints the records of the template that a new zone got, and the records
// that the panel did not add, with the reasons.
func (a *app) printTemplateResult(r dnsTemplateResult) {
	fmt.Fprintf(a.out, "The zone got %s of the DNS template.", plural(len(r.Added), "record", "records"))
	if len(r.Skipped) > 0 {
		fmt.Fprintf(a.out, " The panel did not add %s.", plural(len(r.Skipped), "record", "records"))
	}
	fmt.Fprintln(a.out)
	for _, s := range r.Skipped {
		fmt.Fprintf(a.out, "Record %d: %s\n  %s\n", s.Line, s.Reason, strings.TrimSpace(s.Text))
	}
}
