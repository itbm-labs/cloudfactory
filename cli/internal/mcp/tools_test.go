package mcp

import (
	"encoding/json"
	"net/http"
	"os"
	"regexp"
	"slices"
	"strings"
	"testing"
)

// operation is one method of a path of openapi/openapi.yaml.
type operation struct {
	// lines are the lines of the path parameters and of the method.
	lines []string
	// body are the lines of the request body of the method.
	body []string
}

// document is the part of openapi/openapi.yaml that the tests read, from a simple line scan.
type document struct {
	operations map[string]operation
	// parameters has the name and the place ("query", "path") of each shared parameter.
	parameters map[string][2]string
	schemas    map[string][]string
}

var (
	pathLine      = regexp.MustCompile(`^  (/\S+):\s*$`)
	methodLine    = regexp.MustCompile(`^    (get|post|put|patch|delete):`)
	operationKey  = regexp.MustCompile(`^      ([A-Za-z]+):`)
	pathParams    = regexp.MustCompile(`^    parameters:`)
	entryLine     = regexp.MustCompile(`^    ([A-Za-z0-9]+):\s*$`)
	sharedName    = regexp.MustCompile(`^      name: (\S+)`)
	sharedIn      = regexp.MustCompile(`^      in: (\S+)`)
	inlineParam   = regexp.MustCompile(`name: ([A-Za-z0-9_]+), in: (query|path)`)
	parameterRef  = regexp.MustCompile(`#/components/parameters/([A-Za-z0-9]+)`)
	schemaRef     = regexp.MustCompile(`#/components/schemas/([A-Za-z0-9]+)`)
	templateParam = regexp.MustCompile(`\{([A-Za-z0-9]+)\}`)
)

func readDocument(t *testing.T) document {
	t.Helper()
	data, err := os.ReadFile("../../../openapi/openapi.yaml")
	if err != nil {
		t.Fatal(err)
	}
	doc := document{operations: map[string]operation{}, parameters: map[string][2]string{}, schemas: map[string][]string{}}
	section := ""
	path, key := "", ""
	var shared []string
	inBody := false
	for _, line := range strings.Split(string(data), "\n") {
		switch {
		case !strings.HasPrefix(line, " ") && strings.HasSuffix(line, ":"):
			section, path, key = strings.TrimSuffix(line, ":"), "", ""
			continue
		case strings.HasPrefix(section, "components") && strings.HasPrefix(line, "  ") && !strings.HasPrefix(line, "   ") && strings.HasSuffix(line, ":"):
			section, key = "components/"+strings.TrimSpace(strings.TrimSuffix(line, ":")), ""
			continue
		}
		switch section {
		case "paths":
			if m := pathLine.FindStringSubmatch(line); m != nil {
				path, key, shared, inBody = m[1], "", nil, false
				continue
			}
			if pathParams.MatchString(line) {
				key = "parameters"
				continue
			}
			if m := methodLine.FindStringSubmatch(line); m != nil {
				key = strings.ToUpper(m[1]) + " " + path
				doc.operations[key] = operation{lines: slices.Clone(shared)}
				inBody = false
				continue
			}
			if m := operationKey.FindStringSubmatch(line); m != nil {
				inBody = m[1] == "requestBody"
			}
			if key == "parameters" {
				shared = append(shared, line)
			} else if op, ok := doc.operations[key]; ok {
				op.lines = append(op.lines, line)
				if inBody {
					op.body = append(op.body, line)
				}
				doc.operations[key] = op
			}
		case "components/parameters":
			if m := entryLine.FindStringSubmatch(line); m != nil {
				key = m[1]
				continue
			}
			p := doc.parameters[key]
			if m := sharedName.FindStringSubmatch(line); m != nil {
				p[0] = m[1]
			}
			if m := sharedIn.FindStringSubmatch(line); m != nil {
				p[1] = m[1]
			}
			doc.parameters[key] = p
		case "components/schemas":
			if m := entryLine.FindStringSubmatch(line); m != nil {
				key = m[1]
				continue
			}
			doc.schemas[key] = append(doc.schemas[key], line)
		}
	}
	if len(doc.operations) < 100 || len(doc.parameters) == 0 || len(doc.schemas) < 100 {
		t.Fatalf("the scan of openapi.yaml found %d operations, %d parameters and %d schemas", len(doc.operations), len(doc.parameters), len(doc.schemas))
	}
	return doc
}

// params gives the names of the parameters of an operation in a place ("query" or "path").
func (d document) params(op operation, in string) []string {
	var names []string
	for _, line := range op.lines {
		for _, m := range inlineParam.FindAllStringSubmatch(line, -1) {
			if m[2] == in {
				names = append(names, m[1])
			}
		}
		for _, m := range parameterRef.FindAllStringSubmatch(line, -1) {
			if p := d.parameters[m[1]]; p[1] == in {
				names = append(names, p[0])
			}
		}
	}
	return names
}

// hasProperty is true when the lines, or a schema that they use, have a property with the
// name.
func (d document) hasProperty(lines []string, name string, seen map[string]bool) bool {
	property := regexp.MustCompile(`^\s+` + regexp.QuoteMeta(name) + `:`)
	for _, line := range lines {
		if property.MatchString(line) {
			return true
		}
		for _, m := range schemaRef.FindAllStringSubmatch(line, -1) {
			if !seen[m[1]] {
				seen[m[1]] = true
				if d.hasProperty(d.schemas[m[1]], name, seen) {
					return true
				}
			}
		}
	}
	return false
}

func TestEachToolIsAnOperationOfTheAPI(t *testing.T) {
	doc := readDocument(t)
	for _, tool := range Tools {
		op, ok := doc.operations[tool.Method+" /v1"+tool.Path]
		if !ok {
			t.Errorf("%s: %s /v1%s is not in openapi/openapi.yaml", tool.Name, tool.Method, tool.Path)
			continue
		}
		var template, inPath []string
		for _, m := range templateParam.FindAllStringSubmatch(tool.Path, -1) {
			template = append(template, m[1])
		}
		for _, p := range tool.Params {
			switch p.In {
			case "path":
				inPath = append(inPath, p.apiName())
			case "query":
				if !slices.Contains(doc.params(op, "query"), p.apiName()) {
					t.Errorf("%s: the query parameter %s is not in the operation", tool.Name, p.apiName())
				}
			case "body":
				if tool.Method == http.MethodGet || !doc.hasProperty(op.body, p.apiName(), map[string]bool{}) {
					t.Errorf("%s: the body has no property %s", tool.Name, p.apiName())
				}
			default:
				t.Errorf("%s: the argument %s has the place %q", tool.Name, p.Name, p.In)
			}
		}
		if !slices.Equal(template, inPath) {
			t.Errorf("%s: the path has the parameters %v, the tool gives %v", tool.Name, template, inPath)
		}
		documented := doc.params(op, "path")
		slices.Sort(documented)
		sorted := slices.Sorted(slices.Values(template))
		if !slices.Equal(slices.Compact(documented), sorted) {
			t.Errorf("%s: openapi.yaml gives the path parameters %v, the path has %v", tool.Name, documented, sorted)
		}
	}
}

func TestTheToolNamesAreUniqueSnakeCaseAndInOrder(t *testing.T) {
	snake := regexp.MustCompile(`^[a-z]+(_[a-z]+)*$`)
	seen := map[string]bool{}
	for i, tool := range Tools {
		if !snake.MatchString(tool.Name) {
			t.Errorf("%s is not a snake_case name", tool.Name)
		}
		if seen[tool.Name] {
			t.Errorf("%s is in the table two times", tool.Name)
		}
		seen[tool.Name] = true
		if i > 0 && Tools[i-1].Name > tool.Name {
			t.Errorf("%s must come before %s: the table is in alphabetical order", tool.Name, Tools[i-1].Name)
		}
		if tool.Title == "" || tool.Description == "" || !strings.HasSuffix(tool.Description, ".") {
			t.Errorf("%s needs a title and a description that ends with a full stop", tool.Name)
		}
	}
}

func TestTheInputSchemasAreObjects(t *testing.T) {
	types := []string{"string", "integer", "boolean", "array"}
	for _, tool := range Tools {
		b, err := json.Marshal(tool.InputSchema())
		if err != nil {
			t.Fatal(err)
		}
		var schema struct {
			Type                 string                    `json:"type"`
			Properties           map[string]map[string]any `json:"properties"`
			Required             []string                  `json:"required"`
			AdditionalProperties *bool                     `json:"additionalProperties"`
		}
		if err := json.Unmarshal(b, &schema); err != nil {
			t.Fatal(err)
		}
		if schema.Type != "object" || schema.Properties == nil || schema.AdditionalProperties == nil || *schema.AdditionalProperties {
			t.Errorf("%s: the input schema is not a closed object: %s", tool.Name, b)
		}
		for _, name := range schema.Required {
			if _, ok := schema.Properties[name]; !ok {
				t.Errorf("%s: the required argument %s has no property", tool.Name, name)
			}
		}
		for name, p := range schema.Properties {
			if !slices.Contains(types, p["type"].(string)) || p["description"] == "" {
				t.Errorf("%s: the property %s needs a type and a description: %v", tool.Name, name, p)
			}
			if p["type"] == "array" && p["items"] == nil {
				t.Errorf("%s: the array %s has no items", tool.Name, name)
			}
			if enum, ok := p["enum"].([]any); ok && (len(enum) == 0 || p["type"] != "string") {
				t.Errorf("%s: the enum of %s is not a list of strings", tool.Name, name)
			}
		}
	}
}

// Each write tool is a request that changes data, needs a write scope and tells the client
// that it is not read-only.
func TestTheAnnotationsAgreeWithTheMethodAndTheScope(t *testing.T) {
	config, err := os.ReadFile("../../../api/config/cloudfactory.php")
	if err != nil {
		t.Fatal(err)
	}
	for _, tool := range Tools {
		a := tool.Info(Versions[0]).Annotations
		if a == nil || a.ReadOnlyHint == tool.Write || a.OpenWorldHint || a.Title != tool.Title {
			t.Errorf("%s: the annotations are %+v", tool.Name, a)
		}
		if tool.Write != (tool.Method != http.MethodGet) {
			t.Errorf("%s: a %s tool must have Write %v", tool.Name, tool.Method, !tool.Write)
		}
		if tool.Write && a.ReadOnlyHint {
			t.Errorf("%s changes data, but readOnlyHint is true", tool.Name)
		}
		if !tool.Write && tool.Destructive {
			t.Errorf("%s reads only, but it is destructive", tool.Name)
		}
		suffix := ":read"
		if tool.Write {
			suffix = ":write"
		}
		switch {
		case tool.Scope == "" && strings.HasPrefix(tool.Path, "/jobs"):
		case !strings.HasSuffix(tool.Scope, suffix) || !strings.Contains(string(config), "'"+tool.Scope+"'"):
			t.Errorf("%s: the scope %q is not a %s scope of api/config/cloudfactory.php", tool.Name, tool.Scope, suffix)
		}
	}
}

func TestOldVersionsGetNoNewFieldsOfTheTools(t *testing.T) {
	tool, _ := Find("set_website_power")
	if info := tool.Info("2024-11-05"); info.Annotations != nil || info.Title != "" {
		t.Errorf("2024-11-05 has no annotations and no title: %+v", info)
	}
	if info := tool.Info("2025-03-26"); info.Annotations == nil || info.Title != "" {
		t.Errorf("2025-03-26 has annotations and no title: %+v", info)
	}
	if info := tool.Info("2025-06-18"); info.Annotations == nil || info.Title == "" || !info.Annotations.DestructiveHint {
		t.Errorf("2025-06-18 has annotations and a title: %+v", info)
	}
}

func TestBuildChecksTheArguments(t *testing.T) {
	logs, _ := Find("search_website_logs")
	call, err := logs.Build(json.RawMessage(`{"websiteId":"01m7cqzs80jjfnwd0000000001","q":"wp-login -\"bot\"","summary":true,"limit":50,"status":""}`))
	if err != nil {
		t.Fatal(err)
	}
	if call.Path != "/websites/01m7cqzs80jjfnwd0000000001/logs" || call.Query.Encode() != "limit=50&q=wp-login+-%22bot%22&summary=1" || call.Body != nil {
		t.Errorf("call = %+v, query %s", call, call.Query.Encode())
	}
	for args, want := range map[string]string{
		`[]`:                                 "must be a JSON object",
		`{}`:                                 "give the argument websiteId",
		`{"websiteId":"W1","colour":"red"}`:  `no argument "colour"`,
		`{"websiteId":"W1","limit":"50"}`:    "limit must be an integer",
		`{"websiteId":"W1","limit":2.5}`:     "limit must be an integer",
		`{"websiteId":"W1","limit":0}`:       "limit must be from 1 to 200",
		`{"websiteId":"W1","limit":201}`:     "limit must be from 1 to 200",
		`{"websiteId":"W1","summary":"yes"}`: "summary must be true or false",
		`{"websiteId":"../servers"}`:         "websiteId must be an ID",
		`{"websiteId":"W1/power"}`:           "websiteId must be an ID",
		`{"websiteId":"W1%2Fpower"}`:         "websiteId must be an ID",
		`{"websiteId":"W1?x=1"}`:             "websiteId must be an ID",
		`{"websiteId":""}`:                   "websiteId must be an ID",
		`{"websiteId":7}`:                    "websiteId must be a string",
	} {
		if _, err := logs.Build(json.RawMessage(args)); err == nil || !strings.Contains(err.Error(), want) {
			t.Errorf("%s: error %v, want %q", args, err, want)
		}
	}

	updates, _ := Find("start_wordpress_updates")
	call, err = updates.Build(json.RawMessage(`{"websiteId":"W1","plugins":["akismet","jetpack"],"core":"minor"}`))
	if err != nil {
		t.Fatal(err)
	}
	if b, _ := json.Marshal(call.Body); string(b) != `{"core":"minor","plugins":["akismet","jetpack"]}` {
		t.Errorf("body = %s", b)
	}
	if _, err := updates.Build(json.RawMessage(`{"websiteId":"W1","core":"major"}`)); err == nil || !strings.Contains(err.Error(), "must be one of minor, latest") {
		t.Errorf("enum: %v", err)
	}
	// A tool with body arguments sends an object, also with no arguments.
	if call, _ := updates.Build(json.RawMessage(`{"websiteId":"W1"}`)); call.Body == nil {
		t.Error("no body")
	}
	backup, _ := Find("start_backup")
	if call, _ := backup.Build(json.RawMessage(`{"websiteId":"W1"}`)); call.Body != nil || call.Method != http.MethodPost {
		t.Errorf("start_backup = %+v", call)
	}
}
