package main

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"os"
	"sort"
	"strings"
	"unicode/utf8"

	"github.com/itbm/cloudfactory/cli/internal/client"
)

// Stacks (docs/stacks.md). A stack file names the websites, the database servers and the
// network of one project of one customer. The panel checks the whole file and all limits
// before it makes anything, and an apply with an error makes nothing.
//
// cf reads the file as JSON only and sends its values with no change. The values of the
// environment variables are secrets, and a YAML parser can change a value with no warning (no
// gives false, 0123 gives 83). The order of the members in the file is the order in which the
// panel makes them, so cf keeps the file as bytes and never puts it in a Go map.

// maxStackBytes is the largest stack file that the panel accepts (Stacks::MAX_BYTES).
const maxStackBytes = 262144

// yamlHint tells how to convert a YAML file.
const yamlHint = "cf stacks reads JSON only. Convert a YAML file first, for example: yq -o=json stack.yaml > stack.json"

// stackPlan is the plan of a preview or an apply: what an apply adds, changes and removes.
type stackPlan struct {
	Valid       bool            `json:"valid"`
	Project     stackPlanItem   `json:"project"`
	Environment stackPlanItem   `json:"environment"`
	Members     []stackPlanRow  `json:"members"`
	Counts      map[string]int  `json:"counts"`
	Errors      json.RawMessage `json:"errors"`
}

// stackPlanItem is the project or the environment of a plan.
type stackPlanItem struct {
	Name   string `json:"name"`
	Action string `json:"action"`
}

// stackPlanRow is one member of a plan. The environment has the names of the variables, never
// the values.
type stackPlanRow struct {
	Type    string `json:"type"`
	Name    string `json:"name"`
	Action  string `json:"action"`
	Reason  string `json:"reason"`
	Changes []struct {
		Field string `json:"field"`
		From  any    `json:"from"`
		To    any    `json:"to"`
	} `json:"changes"`
	Environment *struct {
		Set    []string `json:"set"`
		Keep   []string `json:"keep"`
		Remove []string `json:"remove"`
	} `json:"environment"`
}

// stackState is the answer of GET /projects/{id}/stack: the stored file, with null for each
// value of a variable, and each member that the stack made. A field that can be null is an
// any, so that cell shows "-" for null.
type stackState struct {
	AppliedAt   any             `json:"appliedAt"`
	Environment any             `json:"environment"`
	File        json.RawMessage `json:"file"`
	Members     []struct {
		Type         string `json:"type"`
		Name         string `json:"name"`
		ResourceName any    `json:"resourceName"`
		Status       any    `json:"status"`
		Job          *struct {
			Title string  `json:"title"`
			State string  `json:"state"`
			Error *string `json:"error"`
		} `json:"job"`
	} `json:"members"`
}

// stackError is the messages of one path of the file.
type stackError struct {
	path     string
	messages []string
}

// readStackFile reads a stack file, or the standard input for "-". The file must be one JSON
// object. cf sends it with no change.
func (a *app) readStackFile(path string) (json.RawMessage, error) {
	name := "the file " + path
	var r io.Reader
	if path == "-" {
		name = "the standard input"
		r = a.in
		if r == nil {
			r = os.Stdin
		}
	} else {
		f, err := os.Open(path)
		if err != nil {
			return nil, err
		}
		defer f.Close()
		r = f
	}
	b, err := io.ReadAll(io.LimitReader(r, maxStackBytes+1))
	if err != nil {
		return nil, fmt.Errorf("%s: %w", name, err)
	}
	if len(b) > maxStackBytes {
		return nil, fmt.Errorf("%s is larger than 256 KiB", name)
	}
	// A byte order mark is not part of the JSON text.
	b = bytes.TrimPrefix(b, []byte("\xef\xbb\xbf"))
	if !utf8.Valid(b) {
		return nil, fmt.Errorf("%s is not UTF-8 text. Save it as UTF-8", name)
	}
	if t := bytes.TrimLeft(b, " \t\r\n"); len(t) == 0 || t[0] != '{' {
		return nil, fmt.Errorf("%s is not a JSON object. %s", name, yamlHint)
	}
	var raw json.RawMessage
	if err := json.Unmarshal(b, &raw); err != nil {
		var syntax *json.SyntaxError
		if errors.As(err, &syntax) {
			return nil, fmt.Errorf("%s is not valid JSON: %v (byte %d). %s", name, syntax, syntax.Offset, yamlHint)
		}
		return nil, fmt.Errorf("%s is not valid JSON: %v. %s", name, err, yamlHint)
	}
	return raw, nil
}

// stackErrors gives the errors of an answer in the order of the panel, which is the order of
// the file. An empty list ([]) gives none.
func stackErrors(raw json.RawMessage) []stackError {
	dec := json.NewDecoder(bytes.NewReader(raw))
	if t, err := dec.Token(); err != nil || t != json.Delim('{') {
		return nil
	}
	var out []stackError
	for dec.More() {
		t, err := dec.Token()
		if err != nil {
			return out
		}
		path, _ := t.(string)
		var messages []string
		if err := dec.Decode(&messages); err != nil {
			return out
		}
		out = append(out, stackError{path, messages})
	}
	return out
}

// printStackErrors shows each error as PATH: MESSAGE and gives the number of messages.
func (a *app) printStackErrors(list []stackError) int {
	n := 0
	for _, e := range list {
		for _, m := range e.messages {
			fmt.Fprintf(a.out, "%s: %s\n", e.path, oneLine(m))
			n++
		}
	}
	return n
}

// printRawJSON shows an answer of the API with no change to the order of its fields.
func (a *app) printRawJSON(b []byte) error {
	var buf bytes.Buffer
	if err := json.Indent(&buf, b, "", "  "); err != nil {
		return err
	}
	buf.WriteByte('\n')
	_, err := a.out.Write(buf.Bytes())
	return err
}

// sendStack sends a stack file to the panel. The panel gives a 422 answer with an error at the
// path of each wrong value in the file. cf shows each error on its own line.
func (a *app) sendStack(ctx context.Context, path string, body any) (json.RawMessage, error) {
	var out json.RawMessage
	err := a.api.Do(ctx, http.MethodPost, path, nil, body, &out)
	var e *client.Error
	if !errors.As(err, &e) || e.Status != http.StatusUnprocessableEntity || len(e.Fields) == 0 {
		return out, err
	}
	if a.json {
		if a.printRawJSON(e.Body) != nil {
			return nil, err
		}
		return nil, errors.New(e.Message)
	}
	var payload struct {
		Errors json.RawMessage `json:"errors"`
	}
	json.Unmarshal(e.Body, &payload)
	list := stackErrors(payload.Errors)
	if len(list) == 0 {
		for path, messages := range e.Fields {
			list = append(list, stackError{path, messages})
		}
		sort.Slice(list, func(i, j int) bool { return list[i].path < list[j].path })
	}
	a.printStackErrors(list)
	return nil, errors.New(e.Message)
}

// printStackPlan shows what an apply adds, changes and removes, then the errors of the file.
// It gives the number of errors.
func (a *app) printStackPlan(plan stackPlan) int {
	fmt.Fprintf(a.out, "Project:       %s (%s)\nEnvironment:   %s (%s)\n", oneLine(plan.Project.Name), plan.Project.Action,
		oneLine(plan.Environment.Name), plan.Environment.Action)
	rows := make([]map[string]any, 0, len(plan.Members))
	var details []string
	for _, m := range plan.Members {
		rows = append(rows, map[string]any{"type": m.Type, "name": m.Name, "action": m.Action, "reason": m.Reason})
		for _, c := range m.Changes {
			switch {
			case c.Field == "environment" && m.Environment != nil:
				// The line of the names follows.
			case c.From == nil && c.To == nil:
				details = append(details, fmt.Sprintf("%s: %s changes", m.Name, c.Field))
			default:
				details = append(details, fmt.Sprintf("%s: %s %s -> %s", m.Name, c.Field, cell(c.From), cell(c.To)))
			}
		}
		if e := m.Environment; e != nil && len(e.Set)+len(e.Keep)+len(e.Remove) > 0 {
			var parts []string
			for _, p := range []struct {
				verb  string
				names []string
			}{{"set", e.Set}, {"keep", e.Keep}, {"remove", e.Remove}} {
				if len(p.names) > 0 {
					parts = append(parts, p.verb+" "+strings.Join(p.names, ", "))
				}
			}
			details = append(details, fmt.Sprintf("%s: variables: %s", m.Name, strings.Join(parts, "; ")))
		}
	}
	a.table(rows, []string{"type", "name", "action", "reason"})
	if len(details) > 0 {
		fmt.Fprintln(a.out, "\nChanges:")
		for _, d := range details {
			fmt.Fprintf(a.out, "  %s\n", oneLine(d))
		}
	}
	return a.printStackErrors(stackErrors(plan.Errors))
}

// stackErrorCount gives the text "the stack file has N errors".
func stackErrorCount(n int) error {
	if n == 1 {
		return errors.New("the stack file has 1 error")
	}
	return fmt.Errorf("the stack file has %d errors", n)
}

// stacks applies a stack file to a project, or shows the stack of a project.
func (a *app) stacks(ctx context.Context, sub string, args []string) error {
	switch sub {
	case "preview", "apply":
	case "get", "show":
		return a.stackGet(ctx, args)
	default:
		return fmt.Errorf("unknown command stacks %s; see cf help", sub)
	}
	fs := flag.NewFlagSet("stacks "+sub, flag.ContinueOnError)
	file := fs.String("f", "", `the stack file (JSON). "-" reads the standard input.`)
	project := fs.String("project", "", "the name of the project. The panel makes the project when the customer has none with this name.")
	environment := fs.String("environment", "", "the environment of the project. With none, the environment of the last apply, or production.")
	customer := fs.String("customer", "", "the customer ID. With none, it is your customer.")
	prune := fs.Bool("prune", false, "remove the members that the stack made and that are not in the file")
	if err := fs.Parse(args); err != nil {
		return err
	}
	if fs.NArg() > 0 {
		return fmt.Errorf("unknown argument %s; see cf help", fs.Arg(0))
	}
	if *project == "" {
		return errors.New("give --project NAME")
	}
	if *file == "" {
		return errors.New("give the stack file with -f FILE")
	}
	raw, err := a.readStackFile(*file)
	if err != nil {
		return err
	}
	// encoding/json removes only the spaces between the tokens of raw, and writes <, > and &
	// as <, > and &. The values and the order of the members do not change.
	body := map[string]any{"project": *project, "stack": raw, "prune": *prune}
	if *environment != "" {
		body["environment"] = strings.ToLower(*environment)
	}
	if *customer != "" {
		body["customerId"] = *customer
	}
	if sub == "preview" {
		out, err := a.sendStack(ctx, "/stacks/preview", body)
		if err != nil {
			return err
		}
		var plan stackPlan
		if err := json.Unmarshal(out, &plan); err != nil {
			return err
		}
		if a.json {
			if err := a.printRawJSON(out); err != nil {
				return err
			}
		} else {
			a.printStackPlan(plan)
		}
		if !plan.Valid {
			return stackErrorCount(len(stackErrors(plan.Errors)))
		}
		return nil
	}
	out, err := a.sendStack(ctx, "/stacks", body)
	if err != nil {
		return err
	}
	if a.json {
		return a.printRawJSON(out)
	}
	var answer struct {
		Plan stackPlan    `json:"plan"`
		Jobs []client.Job `json:"jobs"`
	}
	if err := json.Unmarshal(out, &answer); err != nil {
		return err
	}
	a.printStackPlan(answer.Plan)
	c := answer.Plan.Counts
	again := ""
	if c["retry"] > 0 {
		again = fmt.Sprintf(", %d made again", c["retry"])
	}
	fmt.Fprintf(a.out, "Applied the stack of the project %s: %d added, %d changed, %d removed%s.\n",
		oneLine(answer.Plan.Project.Name), c["add"], c["change"], c["remove"], again)
	var errs []error
	for _, job := range answer.Jobs {
		if a.noWait {
			fmt.Fprintf(a.out, "Job %s is in the queue: %s\n", job.ID, job.Title)
			continue
		}
		// A failure of one member does not stop the wait for the others.
		errs = append(errs, a.wait(ctx, job.ID))
	}
	if err := errors.Join(errs...); err != nil {
		fmt.Fprintln(a.err, "Apply the stack again to make the failed members again.")
		return err
	}
	return nil
}

// stackGet shows the members that the stack of a project made, the last job of each member,
// and the stored file. The stored file has null for each value of a variable: an apply of it
// keeps the current values, so it can be saved and applied again.
func (a *app) stackGet(ctx context.Context, args []string) error {
	if err := need(args, 1, "a project"); err != nil {
		return err
	}
	fs := flag.NewFlagSet("stacks get", flag.ContinueOnError)
	fileOnly := fs.Bool("file-only", false, "show only the stored file, for example to save it: cf stacks get Shop --file-only > stack.json")
	if err := fs.Parse(args[1:]); err != nil {
		return err
	}
	p, err := a.findProject(ctx, args[0])
	if err != nil {
		return err
	}
	var out json.RawMessage
	if err := a.api.Do(ctx, http.MethodGet, "/projects/"+url.PathEscape(cell(p["id"]))+"/stack", nil, nil, &out); err != nil {
		return err
	}
	if a.json {
		return a.printRawJSON(out)
	}
	var s stackState
	if err := json.Unmarshal(out, &s); err != nil {
		return err
	}
	noFile := len(s.File) == 0 || string(s.File) == "null"
	if *fileOnly {
		if noFile {
			return fmt.Errorf("no stack made the project %s", cell(p["name"]))
		}
		return a.printRawJSON(s.File)
	}
	fmt.Fprintf(a.out, "Project:       %s (%s)\n", cell(p["name"]), cell(p["id"]))
	if s.AppliedAt == nil {
		fmt.Fprintf(a.out, "No stack made this project. Apply a stack file: cf stacks apply -f FILE --project %s\n", cell(p["name"]))
		return nil
	}
	fmt.Fprintf(a.out, "Environment:   %s\nApplied:       %s\n", cell(s.Environment), cell(s.AppliedAt))
	rows := make([]map[string]any, 0, len(s.Members))
	var failed []string
	for _, m := range s.Members {
		row := map[string]any{"type": m.Type, "name": m.Name, "resource": m.ResourceName, "status": m.Status, "job": nil}
		if j := m.Job; j != nil {
			row["job"] = j.Title + ": " + j.State
			if j.State == "failed" && j.Error != nil {
				failed = append(failed, fmt.Sprintf("%s: %s: %s", m.Name, j.Title, *j.Error))
			}
		}
		rows = append(rows, row)
	}
	a.table(rows, []string{"type", "name", "resource", "status", "job"})
	for _, f := range failed {
		fmt.Fprintln(a.out, oneLine(f))
	}
	if len(failed) > 0 {
		fmt.Fprintln(a.out, "Apply the stack again to make the failed members again.")
	}
	if noFile {
		return nil
	}
	fmt.Fprintf(a.out, "\nThe stack file. Each value of a variable is null: an apply of it keeps the current value.\n"+
		"Save it with: cf stacks get %s --file-only > stack.json\n", cell(p["name"]))
	return a.printRawJSON(s.File)
}
