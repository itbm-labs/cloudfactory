package mcp

import (
	"encoding/json"
	"fmt"
	"net/http"
	"net/url"
	"regexp"
	"slices"
	"strconv"
	"strings"
)

// Tool is one tool of the server: a request to the panel API with arguments from the model.
type Tool struct {
	Name        string
	Title       string
	Description string
	Method      string
	// Path is the path after /api/v1, with a {name} for each path parameter, as in
	// openapi/openapi.yaml.
	Path string
	// Scope is the scope that the token needs. An empty scope: the route has no scope of its
	// own, for example the jobs.
	Scope string
	// Admin is true for a route of administrators only.
	Admin bool
	// Write is true for a tool that changes data. The server offers it only with --allow-writes.
	Write       bool
	Destructive bool
	Idempotent  bool
	Params      []Param
	// Redact are the fields of the answer that the model must not get, as object keys with a
	// "." between the keys of each level. The server removes them from the answer.
	Redact []string
}

// Param is one argument of a tool.
type Param struct {
	Name string
	// In is "path", "query" or "body".
	In string
	// API is the name in the path template, the query or the body when it is not Name.
	API string
	// Type is "string", "integer", "boolean" or "array" (an array of strings).
	Type        string
	Description string
	Required    bool
	Enum        []string
	Min, Max    *int
}

func (p Param) apiName() string {
	if p.API != "" {
		return p.API
	}
	return p.Name
}

func idParam(name, of string) Param {
	return Param{Name: name, In: "path", Type: "string", Required: true, Description: "The ID of the " + of + "."}
}

func page() Param {
	return Param{Name: "page", In: "query", Type: "integer", Description: "The page of the list. The first page is 1.", Min: ptr(1)}
}

func perPage(most int) Param {
	return Param{Name: "perPage", In: "query", Type: "integer", Description: "The number of rows on each page.", Min: ptr(1), Max: ptr(most)}
}

func ptr(n int) *int { return &n }

// Tools is the table of the tools. Each path, method and query parameter is in
// openapi/openapi.yaml (tools_test.go).
var Tools = []Tool{
	{
		Name:        "create_dns_record",
		Title:       "Add a DNS record",
		Description: "Adds a record to a DNS zone. The DNS servers get the change in a job for each server.",
		Method:      http.MethodPost,
		Path:        "/dns-zones/{id}/records",
		Scope:       "dns:write",
		Write:       true,
		Params: []Param{
			{Name: "zoneId", In: "path", API: "id", Type: "string", Required: true, Description: "The ID of the DNS zone."},
			{Name: "type", In: "body", Type: "string", Required: true, Enum: []string{"A", "AAAA", "CNAME", "HTTPS", "SVCB", "MX", "TXT", "SRV", "CAA", "TLSA", "NS", "DS"}, Description: "The type of the record."},
			{Name: "name", In: "body", Type: "string", Description: `The name in the zone, for example "www" or "_dmarc". "@" or no value is the zone itself.`},
			{Name: "value", In: "body", Type: "string", Required: true, Description: `A: an IPv4 address. AAAA: an IPv6 address. CNAME, MX and NS: a host name. TXT: the text with no quotation marks around it. SRV: "weight port target". CAA: "flags tag \"value\"". DS: "keytag algorithm digesttype digest". TLSA: "usage selector matchingtype data". HTTPS and SVCB: "target params", for example ". alpn=h3,h2" (the target "." is the name of the record).`},
			{Name: "ttl", In: "body", Type: "integer", Min: ptr(60), Max: ptr(604800), Description: "The TTL in seconds. The default is 3600."},
			{Name: "priority", In: "body", Type: "integer", Min: ptr(0), Max: ptr(65535), Description: "The priority of an MX, SRV, HTTPS or SVCB record, from 0 to 65535. These types must have a priority. For HTTPS and SVCB, 0 is the alias mode. The other types have no priority."},
			{Name: "proxied", In: "body", Type: "boolean", Description: "Send the traffic through the proxy of the DNS provider, for example Cloudflare. Only for an A, AAAA or CNAME record of a zone at a provider with a proxy. The default is false."},
		},
	},
	{
		Name:        "delete_dns_record",
		Title:       "Remove a DNS record",
		Description: "Removes a record from a DNS zone. The panel refuses to remove an NS record of the zone itself.",
		Method:      http.MethodDelete,
		Path:        "/dns-zones/{id}/records/{recordId}",
		Scope:       "dns:write",
		Write:       true,
		Destructive: true,
		Idempotent:  true,
		Params: []Param{
			{Name: "zoneId", In: "path", API: "id", Type: "string", Required: true, Description: "The ID of the DNS zone."},
			idParam("recordId", "record (get_dns_zone shows the records)"),
		},
	},
	{
		Name:        "get_dns_zone",
		Title:       "Get a DNS zone",
		Description: "Gets a DNS zone with its records, its state, its DNSSEC state and the result of the last check of its name servers.",
		Method:      http.MethodGet,
		Path:        "/dns-zones/{id}",
		Scope:       "dns:read",
		Params: []Param{
			{Name: "zoneId", In: "path", API: "id", Type: "string", Required: true, Description: "The ID of the DNS zone."},
		},
	},
	{
		Name:        "get_job",
		Title:       "Get a job",
		Description: "Gets a job: a change that an agent applies on a server. The state is queued, running, succeeded or failed. A failed job has an error.",
		Method:      http.MethodGet,
		Path:        "/jobs/{id}",
		Params: []Param{
			{Name: "jobId", In: "path", API: "id", Type: "string", Required: true, Description: "The ID of the job."},
		},
	},
	{
		Name:        "get_server",
		Title:       "Get a server",
		Description: "Gets a server of the panel: its roles, its state, the version of its agent, its updates and its resources.",
		Method:      http.MethodGet,
		Path:        "/servers/{id}",
		Scope:       "servers:read",
		Admin:       true,
		Params: []Param{
			{Name: "serverId", In: "path", API: "id", Type: "string", Required: true, Description: "The ID of the server."},
		},
	},
	{
		Name:        "get_website",
		Title:       "Get a website",
		Description: "Gets a website: its status, domains, runtime, limits, plan and server.",
		Method:      http.MethodGet,
		Path:        "/websites/{id}",
		Scope:       "websites:read",
		Params: []Param{
			{Name: "websiteId", In: "path", API: "id", Type: "string", Required: true, Description: "The ID of the website."},
		},
	},
	{
		Name:        "get_website_usage",
		Title:       "Get the usage of a website",
		Description: "Gets the resource use of a website over a time range (CPU, memory, disk, processes and I/O), its limits, and its bandwidth in the current month.",
		Method:      http.MethodGet,
		Path:        "/websites/{websiteId}/usage",
		Scope:       "websites:read",
		Params: []Param{
			idParam("websiteId", "website"),
			{Name: "range", In: "query", Type: "string", Enum: []string{"24h", "7d", "30d", "90d", "1y"}, Description: "The time range. The default is 24h."},
		},
	},
	{
		Name:        "get_wordpress",
		Title:       "Get WordPress of a website",
		Description: "Gets WordPress on a website: the versions, the available updates of WordPress, the plugins and the themes, the restore point and the last WP-CLI commands. WordPress is null when the website has none.",
		Method:      http.MethodGet,
		Path:        "/websites/{websiteId}/wordpress",
		Scope:       "websites:read",
		Params:      []Param{idParam("websiteId", "website")},
	},
	{
		Name:        "list_backups",
		Title:       "List the backups of a website",
		Description: "Lists the newest 100 backups (snapshots) of a website, with their time, kind and size.",
		Method:      http.MethodGet,
		Path:        "/websites/{websiteId}/snapshots",
		Scope:       "backups:read",
		Params:      []Param{idParam("websiteId", "website")},
	},
	{
		Name:        "list_databases",
		Title:       "List the databases of a website",
		Description: "Lists the databases and the database users of a website, with their engine and database server.",
		Method:      http.MethodGet,
		Path:        "/websites/{websiteId}/databases",
		Scope:       "databases:read",
		Params:      []Param{idParam("websiteId", "website")},
	},
	{
		Name:        "list_deploys",
		Title:       "List the deploys of a website",
		Description: "Gets the Git repository and the deploy settings of a website, and its last 20 releases with their state and commit. The repository is null when the website has none. The answer has no webhook address and no webhook secret.",
		Method:      http.MethodGet,
		Path:        "/websites/{websiteId}/deploy",
		Scope:       "websites:read",
		Params:      []Param{idParam("websiteId", "website")},
		// The API gives them to a token with websites:write. With them, a signed request to the
		// webhook starts a deploy with no token (DeployController::hook).
		Redact: []string{"source.webhookSecret", "source.webhookUrl"},
	},
	{
		Name:        "list_dns_zones",
		Title:       "List the DNS zones",
		Description: "Lists the DNS zones that the token can see, and the name servers of the panel.",
		Method:      http.MethodGet,
		Path:        "/dns-zones",
		Scope:       "dns:read",
		Params: []Param{
			{Name: "customerId", In: "query", Type: "string", Description: "Only the zones of this customer."},
		},
	},
	{
		Name:        "list_jobs",
		Title:       "List the jobs",
		Description: "Lists the jobs that the token can see, the newest first. A job is a change that an agent applies on a server.",
		Method:      http.MethodGet,
		Path:        "/jobs",
		Params: []Param{
			{Name: "websiteId", In: "query", Type: "string", Description: "Only the jobs of this website."},
			{Name: "serverId", In: "query", Type: "string", Description: "Only the jobs of this server."},
			{Name: "databaseServerId", In: "query", Type: "string", Description: "Only the jobs of this database server."},
			{Name: "dnsZoneId", In: "query", Type: "string", Description: "Only the jobs of this DNS zone."},
			{Name: "state", In: "query", Type: "string", Enum: []string{"queued", "running", "succeeded", "failed"}, Description: "Only the jobs in this state."},
			page(),
			perPage(100),
		},
	},
	{
		Name:        "list_notifications",
		Title:       "List the sent emails",
		Description: "Lists the emails that the panel sent to the users that the token can see, the newest first.",
		Method:      http.MethodGet,
		Path:        "/notifications",
		Scope:       "notifications:read",
		Params: []Param{
			{Name: "state", In: "query", Type: "string", Enum: []string{"queued", "sent", "failed", "skipped"}, Description: "Only the emails in this state."},
			{Name: "event", In: "query", Type: "string", Description: "Only the emails of this event, for example job.failed or uptime.down."},
			page(),
			perPage(200),
		},
	},
	{
		Name:        "list_servers",
		Title:       "List the servers",
		Description: "Lists the servers of the panel with their roles, state and agent version.",
		Method:      http.MethodGet,
		Path:        "/servers",
		Scope:       "servers:read",
		Admin:       true,
	},
	{
		Name:        "list_uptime_checks",
		Title:       "List the uptime checks",
		Description: "Lists the uptime checks of the websites that the token can see. The checks that are down come first.",
		Method:      http.MethodGet,
		Path:        "/uptime-checks",
		Scope:       "websites:read",
		Params: []Param{
			{Name: "state", In: "query", Type: "string", Enum: []string{"pending", "up", "down", "paused"}, Description: "Only the checks in this state."},
			{Name: "websiteId", In: "query", Type: "string", Description: "Only the checks of this website."},
			page(),
			perPage(100),
		},
	},
	{
		Name:        "list_usage_alerts",
		Title:       "List the usage alerts",
		Description: "Lists the usage alerts: a website, a server, a database server, a mailbox or a mail domain that is near a limit. Open and critical alerts come first.",
		Method:      http.MethodGet,
		Path:        "/usage-alerts",
		Scope:       "websites:read",
		Params: []Param{
			{Name: "state", In: "query", Type: "string", Enum: []string{"open", "resolved", "all"}, Description: "The default is open."},
			{Name: "subjectType", In: "query", Type: "string", Enum: []string{"website", "server", "database_server", "mailbox", "mail_domain"}, Description: "Only the alerts of this kind of subject."},
			{Name: "subjectId", In: "query", Type: "string", Description: "Only the alerts of this subject."},
		},
	},
	{
		Name:        "list_websites",
		Title:       "List the websites",
		Description: "Lists the websites that the token can see, with their ID, name, status, domains and runtime.",
		Method:      http.MethodGet,
		Path:        "/websites",
		Scope:       "websites:read",
		Params: []Param{
			{Name: "q", In: "query", Type: "string", Description: "Only the websites with this text in the name."},
			{Name: "status", In: "query", Type: "string", Enum: []string{"starting", "running", "stopping", "stopped", "failed", "moving"}, Description: "Only the websites with this status."},
			page(),
			perPage(100),
		},
	},
	{
		Name:        "run_uptime_check",
		Title:       "Run an uptime check now",
		Description: "Requests the address of an uptime check now, and gives the result. The panel records the result as a result of the schedule.",
		Method:      http.MethodPost,
		Path:        "/websites/{websiteId}/uptime-checks/{checkId}/run",
		Scope:       "websites:write",
		Write:       true,
		Params:      []Param{idParam("websiteId", "website"), idParam("checkId", "uptime check")},
	},
	{
		Name:        "search_website_logs",
		Title:       "Search the logs of a website",
		Description: "Searches the access log of the edge proxy and the output and the errors of the containers of a website. The newest entry comes first. The answer has a next cursor for older entries.",
		Method:      http.MethodGet,
		Path:        "/websites/{websiteId}/logs",
		Scope:       "websites:read",
		Params: []Param{
			idParam("websiteId", "website"),
			{Name: "sources", In: "query", Type: "string", Description: "The sources, with commas between them: access, output and error. The default is all sources."},
			{Name: "q", In: "query", Type: "string", Description: `The words that each entry must have. A phrase in double quotes is one word. A word that starts with "-" must not be in the entry.`},
			{Name: "status", In: "query", Type: "string", Description: "Status codes or classes of the access log, with commas between them, for example 404,5xx."},
			{Name: "method", In: "query", Type: "string", Description: "Request methods of the access log, with commas between them, for example POST."},
			{Name: "client", In: "query", Type: "string", Description: "The IP address of the client, or a network that has the address."},
			{Name: "from", In: "query", Type: "string", Description: "Only the entries at this time (RFC 3339) or later."},
			{Name: "to", In: "query", Type: "string", Description: "Only the entries before this time (RFC 3339)."},
			{Name: "cursor", In: "query", Type: "string", Description: "The next value of the earlier answer of the same search."},
			{Name: "limit", In: "query", Type: "integer", Min: ptr(1), Max: ptr(maxLogEntries), Description: "The largest number of entries. The default is 100."},
			{Name: "summary", In: "query", Type: "boolean", Description: "Also count all the entries that agree with the search."},
		},
	},
	{
		Name:        "set_website_power",
		Title:       "Start, stop or restart a website",
		Description: "Starts, stops or restarts the containers of a website. A stopped website does not serve requests.",
		Method:      http.MethodPost,
		Path:        "/websites/{id}/power",
		Scope:       "websites:write",
		Write:       true,
		Destructive: true,
		Params: []Param{
			{Name: "websiteId", In: "path", API: "id", Type: "string", Required: true, Description: "The ID of the website."},
			{Name: "action", In: "body", Type: "string", Required: true, Enum: []string{"start", "stop", "restart"}, Description: "The change of the website."},
		},
	},
	{
		Name:        "start_backup",
		Title:       "Back up a website now",
		Description: "Makes a manual backup of the files and the databases of a website. The panel keeps only the newest manual backups of the backup policy, so the oldest manual backup can go.",
		Method:      http.MethodPost,
		Path:        "/websites/{websiteId}/snapshots",
		Scope:       "backups:write",
		Write:       true,
		Destructive: true,
		Params:      []Param{idParam("websiteId", "website")},
	},
	{
		Name:        "start_deploy",
		Title:       "Deploy a website from Git",
		Description: "Deploys the branch of the Git repository of a website now: a new release with the build commands and the migration command. The website changes to the new release after a health check.",
		Method:      http.MethodPost,
		Path:        "/websites/{websiteId}/deploy/releases",
		Scope:       "websites:write",
		Write:       true,
		Destructive: true,
		Params:      []Param{idParam("websiteId", "website")},
	},
	{
		Name:        "start_wordpress_updates",
		Title:       "Update WordPress",
		Description: "Updates WordPress, plugins and themes of a website. The agent saves a restore point first, and puts it back when an update or the health check fails.",
		Method:      http.MethodPost,
		Path:        "/websites/{websiteId}/wordpress/updates",
		Scope:       "websites:write",
		Write:       true,
		Destructive: true,
		Params: []Param{
			idParam("websiteId", "website"),
			{Name: "core", In: "body", Type: "string", Enum: []string{"minor", "latest"}, Description: "The update of WordPress itself."},
			{Name: "plugins", In: "body", Type: "array", Description: "The slugs of the plugins to update."},
			{Name: "themes", In: "body", Type: "array", Description: "The slugs of the themes to update."},
			{Name: "all", In: "body", Type: "boolean", Description: "Update WordPress, each plugin and each theme that has an update."},
		},
	},
}

// Find gives the tool with a name.
func Find(name string) (Tool, bool) {
	i := slices.IndexFunc(Tools, func(t Tool) bool { return t.Name == name })
	if i < 0 {
		return Tool{}, false
	}
	return Tools[i], true
}

// InputSchema gives the JSON Schema of the arguments.
func (t Tool) InputSchema() map[string]any {
	props := map[string]any{}
	var required []string
	for _, p := range t.Params {
		s := map[string]any{"type": p.Type, "description": p.Description}
		if p.Type == "array" {
			s["items"] = map[string]any{"type": "string"}
			s["maxItems"] = maxItems
		}
		if p.In == "path" {
			s["pattern"] = pathValue.String()
		}
		if len(p.Enum) > 0 {
			s["enum"] = p.Enum
		}
		if p.Min != nil {
			s["minimum"] = *p.Min
		}
		if p.Max != nil {
			s["maximum"] = *p.Max
		}
		props[p.Name] = s
		if p.Required {
			required = append(required, p.Name)
		}
	}
	schema := map[string]any{"type": "object", "properties": props, "additionalProperties": false}
	if len(required) > 0 {
		schema["required"] = required
	}
	return schema
}

// pathValue is a value of a path parameter: an ID of the panel, for example a ULID. It has no
// "/" and no ".", so that a value cannot reach a different route.
var pathValue = regexp.MustCompile(`^[A-Za-z0-9_-]{1,64}$`)

// maxItems is the largest number of strings in an array argument.
const maxItems = 200

// maxLogEntries is the largest limit of search_website_logs. The API permits 1000 entries, but
// the text of a tool result has space for fewer (MaxText).
const maxLogEntries = 200

// Call is the API request of a tool call.
type Call struct {
	Method string
	Path   string
	Query  url.Values
	// Body is nil for a tool with no body arguments.
	Body map[string]any
}

// Build checks the arguments and gives the API request. The error is a message for the
// model.
func (t Tool) Build(arguments json.RawMessage) (Call, error) {
	args := map[string]json.RawMessage{}
	if trimmed := strings.TrimSpace(string(arguments)); trimmed != "" && trimmed != "null" {
		if !strings.HasPrefix(trimmed, "{") {
			return Call{}, fmt.Errorf("the arguments must be a JSON object")
		}
		if err := json.Unmarshal(arguments, &args); err != nil {
			return Call{}, fmt.Errorf("the arguments are not valid: %v", err)
		}
	}
	for name := range args {
		if !slices.ContainsFunc(t.Params, func(p Param) bool { return p.Name == name }) {
			return Call{}, fmt.Errorf("the tool %s has no argument %q", t.Name, name)
		}
	}
	r := Call{Method: t.Method, Path: t.Path, Query: url.Values{}}
	for _, p := range t.Params {
		raw, ok := args[p.Name]
		// A model often gives null or "" for an argument that it does not use.
		if !ok || string(raw) == "null" || (!p.Required && string(raw) == `""`) {
			if p.Required {
				return Call{}, fmt.Errorf("give the argument %s", p.Name)
			}
			continue
		}
		value, text, err := p.parse(raw)
		if err != nil {
			return Call{}, fmt.Errorf("the argument %s %v", p.Name, err)
		}
		switch p.In {
		case "path":
			if !pathValue.MatchString(text) {
				return Call{}, fmt.Errorf("the argument %s must be an ID of letters, digits, \"-\" and \"_\", for example from a list tool", p.Name)
			}
			r.Path = strings.Replace(r.Path, "{"+p.apiName()+"}", url.PathEscape(text), 1)
		case "query":
			r.Query.Set(p.apiName(), text)
		case "body":
			if r.Body == nil {
				r.Body = map[string]any{}
			}
			r.Body[p.apiName()] = value
		}
	}
	if r.Body == nil && slices.ContainsFunc(t.Params, func(p Param) bool { return p.In == "body" }) {
		r.Body = map[string]any{}
	}
	return r, nil
}

// parse checks one argument. It gives the value for a JSON body and the text for a path or a
// query.
func (p Param) parse(raw json.RawMessage) (any, string, error) {
	switch p.Type {
	case "string":
		var s string
		if json.Unmarshal(raw, &s) != nil {
			return nil, "", fmt.Errorf("must be a string")
		}
		if len(p.Enum) > 0 && !slices.Contains(p.Enum, s) {
			return nil, "", fmt.Errorf("must be one of %s", strings.Join(p.Enum, ", "))
		}
		return s, s, nil
	case "integer":
		var f float64
		if json.Unmarshal(raw, &f) != nil || f != float64(int64(f)) {
			return nil, "", fmt.Errorf("must be an integer")
		}
		n := int(f)
		switch {
		case p.Min != nil && p.Max != nil && (n < *p.Min || n > *p.Max):
			return nil, "", fmt.Errorf("must be from %d to %d", *p.Min, *p.Max)
		case p.Min != nil && n < *p.Min:
			return nil, "", fmt.Errorf("must be %d or more", *p.Min)
		}
		return n, strconv.Itoa(n), nil
	case "boolean":
		var b bool
		if json.Unmarshal(raw, &b) != nil {
			return nil, "", fmt.Errorf("must be true or false")
		}
		// Laravel accepts 1 and 0 for a boolean in the query, not true and false.
		if b {
			return true, "1", nil
		}
		return false, "0", nil
	case "array":
		var list []string
		if json.Unmarshal(raw, &list) != nil {
			return nil, "", fmt.Errorf("must be an array of strings")
		}
		if len(list) > maxItems {
			return nil, "", fmt.Errorf("can have at most %d items", maxItems)
		}
		return list, strings.Join(list, ","), nil
	}
	return nil, "", fmt.Errorf("has an unknown type %s", p.Type)
}
