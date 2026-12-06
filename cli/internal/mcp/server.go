// Package mcp gives the panel API to AI tools with the Model Context Protocol (MCP). The
// server reads JSON-RPC 2.0 messages from stdin and writes the answers to stdout, one message
// on each line. It writes its log only to stderr. It uses only the public API of the panel,
// with the token of the CLI.
package mcp

import (
	"bufio"
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"maps"
	"net/http"
	"slices"
	"sort"
	"strings"
	"unicode/utf8"

	"github.com/itbm/cloudfactory/cli/internal/client"
)

// Versions are the protocol versions of the server, the newest first.
var Versions = []string{"2025-11-25", "2025-06-18", "2025-03-26", "2024-11-05"}

// The error codes of JSON-RPC 2.0.
const (
	codeParse          = -32700
	codeInvalidRequest = -32600
	codeMethodNotFound = -32601
	codeInvalidParams  = -32602
	codeInternal       = -32603
)

// maxMessage is the largest message that the server reads.
const maxMessage = 4 << 20

// MaxText is the largest text of a tool result. A longer answer of the panel is cut.
const MaxText = 100_000

// instructions is the text that the client can give to the model.
const instructions = "These tools use the API of a Cloudfactory hosting panel with the scopes of one token, and a change gives a job that get_job shows."

// Options are the settings of a server.
type Options struct {
	API *client.Client
	// Version is the version of the CLI.
	Version string
	// AllowWrites offers the tools that change data.
	AllowWrites bool
	// Tools is the list of the tools to offer. Empty: all tools.
	Tools []string
	// Log gets a line for each tool call. It can be nil.
	Log io.Writer
}

// Server is an MCP server for one client. It does one request at a time.
type Server struct {
	opts     Options
	only     map[string]bool
	protocol string
	me       *identity
}

// identity is the part of GET /v1/me that selects the tools. "scopes" is the list of scopes
// that the API enforces for the token: for an API token, its scopes with the read scope of each
// write scope; for a sign-in session, the scopes of the team role.
type identity struct {
	Role   string   `json:"role"`
	Scopes []string `json:"scopes"`
}

// New gives a server. It refuses a name in Options.Tools that is not a tool.
func New(opts Options) (*Server, error) {
	s := &Server{opts: opts}
	if opts.Log == nil {
		s.opts.Log = io.Discard
	}
	for _, name := range opts.Tools {
		name = strings.TrimSpace(name)
		if name == "" {
			continue
		}
		if _, ok := Find(name); !ok {
			names := make([]string, len(Tools))
			for i, t := range Tools {
				names[i] = t.Name
			}
			return nil, fmt.Errorf("there is no tool %q. The tools are: %s", name, strings.Join(names, ", "))
		}
		if s.only == nil {
			s.only = map[string]bool{}
		}
		s.only[name] = true
	}
	return s, nil
}

type message struct {
	line    []byte
	tooLong bool
}

// Serve reads the messages from in and writes the answers to out. It returns nil at the end of
// in, and the error of the context when the context ends.
func (s *Server) Serve(ctx context.Context, in io.Reader, out io.Writer) error {
	messages := make(chan message)
	failed := make(chan error, 1)
	done := make(chan struct{})
	defer close(done)
	go func() {
		r := bufio.NewReaderSize(in, 64<<10)
		for {
			line, tooLong, err := readLine(r)
			if len(line) > 0 || tooLong {
				select {
				case messages <- message{line, tooLong}:
				case <-done:
					return
				}
			}
			if err != nil {
				failed <- err
				return
			}
		}
	}()
	for {
		select {
		case <-ctx.Done():
			return ctx.Err()
		case err := <-failed:
			if errors.Is(err, io.EOF) {
				return nil
			}
			return err
		case m := <-messages:
			answer := s.handleLine(ctx, m)
			if answer == nil {
				continue
			}
			if _, err := out.Write(append(answer, '\n')); err != nil {
				return err
			}
		}
	}
}

// readLine reads one line. A line longer than maxMessage is read to its end and dropped.
func readLine(r *bufio.Reader) (line []byte, tooLong bool, err error) {
	for {
		part, err := r.ReadSlice('\n')
		if !tooLong {
			if len(line)+len(part) > maxMessage {
				tooLong, line = true, nil
			} else {
				line = append(line, part...)
			}
		}
		if errors.Is(err, bufio.ErrBufferFull) {
			continue
		}
		return line, tooLong, err
	}
}

type rpcError struct {
	Code    int    `json:"code"`
	Message string `json:"message"`
}

type response struct {
	JSONRPC string          `json:"jsonrpc"`
	ID      json.RawMessage `json:"id"`
	Result  any             `json:"result,omitempty"`
	Error   *rpcError       `json:"error,omitempty"`
}

var null = json.RawMessage("null")

func failure(id json.RawMessage, code int, text string) *response {
	if len(id) == 0 {
		id = null
	}
	return &response{JSONRPC: "2.0", ID: id, Error: &rpcError{Code: code, Message: text}}
}

func encode(v any) []byte {
	b, err := json.Marshal(v)
	if err != nil {
		b, _ = json.Marshal(failure(nil, codeInternal, "The server could not encode the answer."))
	}
	return b
}

// handleLine gives the answer to one line, or nil for no answer.
func (s *Server) handleLine(ctx context.Context, m message) []byte {
	if m.tooLong {
		return encode(failure(nil, codeInvalidRequest, fmt.Sprintf("The message is larger than %d bytes.", maxMessage)))
	}
	line := bytes.TrimSpace(m.line)
	if len(line) == 0 {
		return nil
	}
	if !json.Valid(line) {
		return encode(failure(nil, codeParse, "Parse error: the message is not valid JSON."))
	}
	if line[0] != '[' {
		if r := s.handle(ctx, line); r != nil {
			return encode(r)
		}
		return nil
	}
	// Only the protocol version 2025-03-26 has batches.
	if s.protocol != "2025-03-26" {
		return encode(failure(nil, codeInvalidRequest, "This server does not accept a batch with the protocol version "+s.version()+". Send one message on each line."))
	}
	var batch []json.RawMessage
	if json.Unmarshal(line, &batch) != nil || len(batch) == 0 {
		return encode(failure(nil, codeInvalidRequest, "The batch is empty."))
	}
	var answers []*response
	for _, raw := range batch {
		if r := s.handle(ctx, raw); r != nil {
			answers = append(answers, r)
		}
	}
	if len(answers) == 0 {
		return nil
	}
	return encode(answers)
}

// handle gives the answer to one message, or nil for a notification and for an answer of the
// client.
func (s *Server) handle(ctx context.Context, raw json.RawMessage) *response {
	var m struct {
		JSONRPC string          `json:"jsonrpc"`
		ID      json.RawMessage `json:"id"`
		Method  string          `json:"method"`
		Params  json.RawMessage `json:"params"`
		Result  json.RawMessage `json:"result"`
		Error   json.RawMessage `json:"error"`
	}
	raw = bytes.TrimSpace(raw)
	if len(raw) == 0 || raw[0] != '{' || json.Unmarshal(raw, &m) != nil {
		return failure(validID(m.ID), codeInvalidRequest, "Invalid request: a message is a JSON-RPC 2.0 object.")
	}
	if m.Method == "" && (m.Result != nil || m.Error != nil) {
		// The server sends no requests, so it ignores an answer.
		return nil
	}
	notification := m.ID == nil
	if !notification && validID(m.ID) == nil {
		return failure(nil, codeInvalidRequest, "Invalid request: the id must be a string or a number.")
	}
	if m.JSONRPC != "2.0" || m.Method == "" {
		if notification {
			return nil
		}
		return failure(m.ID, codeInvalidRequest, `Invalid request: give "jsonrpc": "2.0" and a method.`)
	}
	// A notification gets no answer. The server has no work for the notifications of the
	// protocol, for example notifications/initialized, and it does not run a method for a
	// request with no id.
	if notification {
		return nil
	}
	result, err := s.call(ctx, m.Method, m.Params)
	if err != nil {
		return failure(m.ID, err.Code, err.Message)
	}
	return &response{JSONRPC: "2.0", ID: m.ID, Result: result}
}

// validID gives the id when it is a string or a number, else nil.
func validID(id json.RawMessage) json.RawMessage {
	var v any
	if len(id) == 0 || json.Unmarshal(id, &v) != nil {
		return nil
	}
	switch v.(type) {
	case string, float64:
		return id
	}
	return nil
}

// params decodes the params of a request into v. No params is the same as {}.
func params(raw json.RawMessage, v any) *rpcError {
	trimmed := bytes.TrimSpace(raw)
	if len(trimmed) == 0 || string(trimmed) == "null" {
		return nil
	}
	if trimmed[0] != '{' || json.Unmarshal(trimmed, v) != nil {
		return &rpcError{codeInvalidParams, "Invalid params: the params must be an object with the fields of the method."}
	}
	return nil
}

func (s *Server) call(ctx context.Context, method string, raw json.RawMessage) (any, *rpcError) {
	switch method {
	case "initialize":
		var p struct {
			ProtocolVersion string `json:"protocolVersion"`
		}
		if err := params(raw, &p); err != nil {
			return nil, err
		}
		if p.ProtocolVersion == "" {
			return nil, &rpcError{codeInvalidParams, "Invalid params: give protocolVersion."}
		}
		s.protocol = Versions[0]
		if slices.Contains(Versions, p.ProtocolVersion) {
			s.protocol = p.ProtocolVersion
		}
		info := map[string]any{"name": "cloudfactory", "version": s.opts.Version}
		if s.since("2025-06-18") {
			info["title"] = "Cloudfactory"
		}
		return map[string]any{
			"protocolVersion": s.protocol,
			"capabilities":    map[string]any{"tools": map[string]any{"listChanged": false}},
			"serverInfo":      info,
			"instructions":    instructions,
		}, nil
	case "ping":
		return struct{}{}, nil
	case "tools/list":
		var p struct {
			Cursor *string `json:"cursor"`
		}
		if err := params(raw, &p); err != nil {
			return nil, err
		}
		// All tools are on one page, so no cursor is valid.
		if p.Cursor != nil && *p.Cursor != "" {
			return nil, &rpcError{codeInvalidParams, "Invalid params: the cursor is not valid."}
		}
		return s.list(ctx)
	case "tools/call":
		var p struct {
			Name      string          `json:"name"`
			Arguments json.RawMessage `json:"arguments"`
		}
		if err := params(raw, &p); err != nil {
			return nil, err
		}
		t, ok := Find(p.Name)
		if !ok {
			return nil, &rpcError{codeInvalidParams, fmt.Sprintf("Unknown tool: %q.", p.Name)}
		}
		return s.run(ctx, t, p.Arguments), nil
	}
	return nil, &rpcError{codeMethodNotFound, fmt.Sprintf("Method not found: %s.", method)}
}

// version gives the protocol version of the session. Before initialize, it is the newest.
func (s *Server) version() string {
	if s.protocol == "" {
		return Versions[0]
	}
	return s.protocol
}

// since is true when the protocol version of the session is v or newer. The versions are
// dates, so the order of the text is the order of the versions.
func (s *Server) since(v string) bool { return s.version() >= v }

// identity gets the role and the scopes of the token one time.
func (s *Server) identity(ctx context.Context) (*identity, error) {
	if s.me != nil {
		return s.me, nil
	}
	var me identity
	if err := s.opts.API.Do(ctx, http.MethodGet, "/me", nil, nil, &me); err != nil {
		return nil, err
	}
	s.me = &me
	return s.me, nil
}

// refusal gives the reason why the server does not offer a tool, or "" when it offers it.
// me can be nil when the server did not read the token yet.
func (s *Server) refusal(t Tool, me *identity) string {
	switch {
	case s.only != nil && !s.only[t.Name]:
		return fmt.Sprintf("The tool %s is not in the --tools list of this server.", t.Name)
	case t.Write && !s.opts.AllowWrites:
		return fmt.Sprintf("The tool %s changes data. This server is read-only: start cf mcp with --allow-writes to use it.", t.Name)
	case me == nil:
		return ""
	case t.Admin && me.Role != "administrator":
		return fmt.Sprintf("Only an administrator can use the tool %s.", t.Name)
	case t.Scope != "" && !slices.Contains(me.Scopes, t.Scope):
		return fmt.Sprintf("The token does not have the scope %s that the tool %s needs.", t.Scope, t.Name)
	}
	return ""
}

type annotations struct {
	Title           string `json:"title,omitempty"`
	ReadOnlyHint    bool   `json:"readOnlyHint"`
	DestructiveHint bool   `json:"destructiveHint"`
	IdempotentHint  bool   `json:"idempotentHint"`
	OpenWorldHint   bool   `json:"openWorldHint"`
}

// ToolInfo is a tool in the answer to tools/list.
type ToolInfo struct {
	Name        string         `json:"name"`
	Title       string         `json:"title,omitempty"`
	Description string         `json:"description"`
	InputSchema map[string]any `json:"inputSchema"`
	Annotations *annotations   `json:"annotations,omitempty"`
}

// Info gives the tool as tools/list shows it in a protocol version.
func (t Tool) Info(version string) ToolInfo {
	info := ToolInfo{Name: t.Name, Description: t.Description, InputSchema: t.InputSchema()}
	if version >= "2025-06-18" {
		info.Title = t.Title
	}
	if version >= "2025-03-26" {
		info.Annotations = &annotations{
			Title:           t.Title,
			ReadOnlyHint:    !t.Write,
			DestructiveHint: t.Destructive,
			// A read has no effect, so the same read again has no more effect.
			IdempotentHint: !t.Write || t.Idempotent,
			OpenWorldHint:  false,
		}
	}
	return info
}

func (s *Server) list(ctx context.Context) (any, *rpcError) {
	me, err := s.identity(ctx)
	if err != nil {
		return nil, &rpcError{codeInternal, "The panel did not give the scopes of the token: " + apiError(err)}
	}
	tools := []ToolInfo{}
	for _, t := range Tools {
		if s.refusal(t, me) == "" {
			tools = append(tools, t.Info(s.version()))
		}
	}
	return map[string]any{"tools": tools}, nil
}

type content struct {
	Type string `json:"type"`
	Text string `json:"text"`
}

type toolResult struct {
	Content           []content `json:"content"`
	StructuredContent any       `json:"structuredContent,omitempty"`
	IsError           bool      `json:"isError,omitempty"`
}

func (s *Server) toolError(t Tool, text string) toolResult {
	fmt.Fprintf(s.opts.Log, "cf mcp: %s: error: %s\n", t.Name, strings.ReplaceAll(text, "\n", " "))
	return toolResult{Content: []content{{"text", text}}, IsError: true}
}

// run calls the API for a tool. Each problem is a tool result with isError, so that the
// model can read it.
func (s *Server) run(ctx context.Context, t Tool, arguments json.RawMessage) toolResult {
	if reason := s.refusal(t, nil); reason != "" {
		return s.toolError(t, reason)
	}
	me, err := s.identity(ctx)
	if err != nil {
		return s.toolError(t, "The panel did not give the scopes of the token: "+apiError(err))
	}
	if reason := s.refusal(t, me); reason != "" {
		return s.toolError(t, reason)
	}
	req, err := t.Build(arguments)
	if err != nil {
		return s.toolError(t, "Invalid arguments: "+err.Error()+".")
	}
	var body any
	if req.Body != nil {
		body = req.Body
	}
	var answer json.RawMessage
	if err := s.opts.API.Do(ctx, req.Method, req.Path, req.Query, body, &answer); err != nil {
		return s.toolError(t, apiError(err))
	}
	fmt.Fprintf(s.opts.Log, "cf mcp: %s: %s %s\n", t.Name, req.Method, req.Path)
	for _, path := range t.Redact {
		answer = redact(answer, strings.Split(path, "."))
	}
	return s.result(answer)
}

// field is one field of a JSON object.
type field struct {
	key   string
	value json.RawMessage
}

// fields gives the fields of a JSON object in the order of the text, or false when the text is
// not an object.
func fields(raw json.RawMessage) ([]field, bool) {
	dec := json.NewDecoder(bytes.NewReader(raw))
	if tok, err := dec.Token(); err != nil || tok != json.Delim('{') {
		return nil, false
	}
	var list []field
	for dec.More() {
		tok, err := dec.Token()
		if err != nil {
			return nil, false
		}
		key, _ := tok.(string)
		var value json.RawMessage
		if err := dec.Decode(&value); err != nil {
			return nil, false
		}
		list = append(list, field{key, value})
	}
	return list, true
}

// object gives the JSON text of the fields, in their order.
func object(list []field) json.RawMessage {
	var b bytes.Buffer
	b.WriteByte('{')
	for i, f := range list {
		if i > 0 {
			b.WriteByte(',')
		}
		key, _ := json.Marshal(f.key)
		b.Write(key)
		b.WriteByte(':')
		b.Write(f.value)
	}
	b.WriteByte('}')
	return b.Bytes()
}

// redact removes the field at a path of object keys from an answer. The other fields keep
// their order. An answer with no object at the path does not change.
func redact(answer json.RawMessage, path []string) json.RawMessage {
	list, ok := fields(answer)
	if !ok || len(path) == 0 {
		return answer
	}
	kept := list[:0]
	for _, f := range list {
		if f.key == path[0] {
			if len(path) == 1 {
				continue
			}
			f.value = redact(f.value, path[1:])
		}
		kept = append(kept, f)
	}
	return object(kept)
}

// apiError gives the text of an error of the panel, with the field errors.
func apiError(err error) string {
	var e *client.Error
	if !errors.As(err, &e) {
		return "The request to the panel failed: " + err.Error()
	}
	// The message of a validation error is the first field error, so the fields replace it.
	if len(e.Fields) > 0 {
		lines := []string{fmt.Sprintf("The panel answered with status %d:", e.Status)}
		for _, field := range slices.Sorted(maps.Keys(e.Fields)) {
			lines = append(lines, field+": "+strings.Join(e.Fields[field], " "))
		}
		return strings.Join(lines, "\n")
	}
	return fmt.Sprintf("The panel answered with status %d: %s", e.Status, e.Message)
}

// result gives the answer of the panel as text, and as structured content when the protocol
// version has it.
func (s *Server) result(answer json.RawMessage) toolResult {
	answer = bytes.TrimSpace(answer)
	if len(answer) == 0 {
		return toolResult{Content: []content{{"text", "The panel did the request. Its answer has no data."}}}
	}
	text, cut := pretty(answer), ""
	if len(text) > MaxText {
		if short, note, ok := shorten(answer); ok {
			text, cut = short, note
		} else {
			text, cut = limit(text, MaxText)
		}
	}
	r := toolResult{Content: []content{{"text", text}}}
	if cut != "" {
		r.Content = append(r.Content, content{"text", cut})
	}
	var structured map[string]any
	if cut == "" && s.since("2025-06-18") && json.Unmarshal(answer, &structured) == nil && structured != nil {
		r.StructuredContent = structured
	}
	if note := jobNote(answer); note != "" {
		r.Content = append(r.Content, content{"text", note})
	}
	return r
}

// pretty gives the JSON text with indents.
func pretty(answer []byte) string {
	var b bytes.Buffer
	if json.Indent(&b, unescapeSlashes(answer), "", "  ") != nil {
		return string(answer)
	}
	return b.String()
}

// shorten gives the text of an answer that is too large with only the first items of its
// largest list, and a note. Thus the text stays JSON and keeps the other fields, for example
// the next cursor and the counts. It gives false when the answer is not an object with a list,
// or when not even one item fits.
func shorten(answer json.RawMessage) (string, string, bool) {
	list, ok := fields(answer)
	if !ok {
		return "", "", false
	}
	largest := -1
	var items []json.RawMessage
	for i, f := range list {
		var values []json.RawMessage
		if bytes.HasPrefix(f.value, []byte("[")) && (largest < 0 || len(f.value) > len(list[largest].value)) && json.Unmarshal(f.value, &values) == nil {
			largest, items = i, values
		}
	}
	if largest < 0 || len(items) < 2 {
		return "", "", false
	}
	text := func(n int) string {
		var b bytes.Buffer
		b.WriteByte('[')
		for i, item := range items[:n] {
			if i > 0 {
				b.WriteByte(',')
			}
			b.Write(item)
		}
		b.WriteByte(']')
		short := slices.Clone(list)
		short[largest].value = b.Bytes()
		return pretty(object(short))
	}
	// The smallest number of items that does not fit, so one item less fits.
	n := sort.Search(len(items), func(n int) bool { return len(text(n)) > MaxText }) - 1
	if n < 1 {
		return "", "", false
	}
	note := fmt.Sprintf("The answer is too large: the text shows only the first %d of the %d items of %q. A next page or a next cursor of the answer starts after all the %d items. Use the filters, or a smaller limit or page size, to see each item.", n, len(items), list[largest].key, len(items))
	return text(n), note, true
}

// unescapeSlashes changes each "\/" in the strings of a JSON text to "/". The panel escapes
// each slash, and the addresses are easier to read without the escapes.
func unescapeSlashes(answer []byte) []byte {
	if !bytes.Contains(answer, []byte(`\/`)) {
		return answer
	}
	out := make([]byte, 0, len(answer))
	for i := 0; i < len(answer); i++ {
		if answer[i] == '\\' && i+1 < len(answer) {
			if answer[i+1] != '/' {
				out = append(out, answer[i])
			}
			out = append(out, answer[i+1])
			i++
			continue
		}
		out = append(out, answer[i])
	}
	return out
}

// limit cuts a text after at most n bytes, at the start of a character, and gives a note.
func limit(text string, n int) (string, string) {
	if len(text) <= n {
		return text, ""
	}
	end := n
	for end > 0 && !utf8.RuneStart(text[end]) {
		end--
	}
	return text[:end], fmt.Sprintf("The answer is cut at %d of %d bytes, so the text is not complete JSON. Use the filters or the page arguments of the tool for a smaller answer.", end, len(text))
}

// jobNote tells the model about the jobs of a change: the panel answers before the agent
// does the work.
func jobNote(answer json.RawMessage) string {
	type job struct {
		ID    string `json:"id"`
		Title string `json:"title"`
		State string `json:"state"`
	}
	var a struct {
		Job  *job  `json:"job"`
		Jobs []job `json:"jobs"`
	}
	if json.Unmarshal(answer, &a) != nil {
		return ""
	}
	jobs := a.Jobs
	if a.Job != nil && a.Job.ID != "" {
		jobs = append([]job{*a.Job}, jobs...)
	}
	if len(jobs) == 0 {
		return ""
	}
	lines := make([]string, len(jobs))
	for i, j := range jobs {
		lines[i] = fmt.Sprintf("- %s: %s (%s)", j.ID, j.Title, j.State)
	}
	return "The panel accepted the change. An agent does the work in these jobs. get_job with the job ID shows the state of a job:\n" + strings.Join(lines, "\n")
}
