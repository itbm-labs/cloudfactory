package sshwire

import (
	"bytes"
	"encoding/json"
	"errors"
	"io"
	"strings"
	"testing"
	"unicode/utf8"
)

func TestEachFrameGoesThroughUnchanged(t *testing.T) {
	cmd := "rsync --server -logDtpre.iLsfxCIvu . /app/"
	hello, _ := json.Marshal(HelloMsg{V: Version, Command: &cmd, Client: "192.0.2.10"})
	size, _ := json.Marshal(SizeMsg{Cols: 132, Rows: 43})
	frames := []struct {
		kind byte
		p    []byte
	}{
		{Hello, hello},
		{Input, []byte("keys\r")},
		{Resize, size},
		{InputEnd, nil},
		{Output, []byte("out\x00\xff")},
		{ErrOutput, []byte("err\n")},
		{Result, []byte(`{"exit":3}`)},
	}
	var buf bytes.Buffer
	for _, f := range frames {
		if err := Write(&buf, f.kind, f.p); err != nil {
			t.Fatalf("write %q: %v", f.kind, err)
		}
	}
	for _, f := range frames {
		kind, p, err := Read(&buf, MaxHello)
		if err != nil || kind != f.kind || !bytes.Equal(p, f.p) {
			t.Fatalf("read %q = %q %q, %v", f.kind, kind, p, err)
		}
	}
	if _, _, err := Read(&buf, MaxHello); err != io.EOF {
		t.Fatalf("after the last frame: %v, want io.EOF", err)
	}
}

func TestWriteDividesLargeDataAndRefusesLargeMessages(t *testing.T) {
	var buf bytes.Buffer
	data := bytes.Repeat([]byte("x"), 2*MaxData+5)
	if err := Write(&buf, Output, data); err != nil {
		t.Fatal(err)
	}
	var got []byte
	for _, want := range []int{MaxData, MaxData, 5} {
		kind, p, err := Read(&buf, MaxData)
		if err != nil || kind != Output || len(p) != want {
			t.Fatalf("frame %q of %d bytes, %v; want %d bytes", kind, len(p), err, want)
		}
		got = append(got, p...)
	}
	if !bytes.Equal(got, data) || buf.Len() != 0 {
		t.Fatalf("the data changed, or more frames came (%d bytes)", buf.Len())
	}
	// No frame for empty data.
	if err := Write(&buf, Input, nil); err != nil || buf.Len() != 0 {
		t.Fatalf("empty input wrote %d bytes, %v", buf.Len(), err)
	}
	for _, kind := range []byte{Resize, Result, InputEnd} {
		if err := Write(&buf, kind, make([]byte, MaxMessage+1)); !errors.Is(err, ErrFrame) {
			t.Fatalf("a large frame %q was not refused: %v", kind, err)
		}
	}
	if err := Write(&buf, Hello, make([]byte, MaxHello+1)); !errors.Is(err, ErrFrame) {
		t.Fatalf("a large hello was not refused: %v", err)
	}
	if err := Write(&buf, 'X', nil); !errors.Is(err, ErrFrame) {
		t.Fatalf("an unknown type was not refused: %v", err)
	}
	if buf.Len() != 0 {
		t.Fatalf("a refused frame wrote %d bytes", buf.Len())
	}
}

// frame gives a frame with any length in its header.
func frame(kind byte, size uint32, content []byte) []byte {
	return append([]byte{kind, byte(size >> 24), byte(size >> 16), byte(size >> 8), byte(size)}, content...)
}

func TestReadRefusesBadFrames(t *testing.T) {
	for name, tc := range map[string]struct {
		in   []byte
		max  int
		want error
	}{
		"larger than max":            {frame(Input, 11, make([]byte, 11)), 10, ErrFrame},
		"larger than the data limit": {frame(Output, MaxData+1, nil), MaxHello, ErrFrame},
		"a large resize":             {frame(Resize, MaxMessage+1, nil), MaxData, ErrFrame},
		"a large result":             {frame(Result, MaxMessage+1, nil), MaxData, ErrFrame},
		"a large hello":              {frame(Hello, MaxHello+1, nil), 1 << 30, ErrFrame},
		"4 GiB":                      {frame(Output, 0xffffffff, nil), MaxData, ErrFrame},
		"an unknown type":            {frame('X', 0, nil), MaxData, ErrFrame},
		"a short header":             {[]byte{Input, 0, 0}, MaxData, io.ErrUnexpectedEOF},
		"short content":              {frame(Input, 4, []byte("ab")), MaxData, io.ErrUnexpectedEOF},
		"no content":                 {frame(Input, 4, nil), MaxData, io.ErrUnexpectedEOF},
	} {
		t.Run(name, func(t *testing.T) {
			if _, _, err := Read(bytes.NewReader(tc.in), tc.max); !errors.Is(err, tc.want) {
				t.Fatalf("got %v, want %v", err, tc.want)
			}
		})
	}
}

func TestDecodeHello(t *testing.T) {
	h, err := DecodeHello([]byte(`{"v":1,"command":"ls -la","tty":true,"term":"xterm","cols":120,"rows":40,"client":"2001:db8::1"}`))
	if err != nil || h.Command == nil || *h.Command != "ls -la" || !h.TTY || h.Term != "xterm" || h.Cols != 120 || h.Rows != 40 || h.Client != "2001:db8::1" {
		t.Fatalf("hello = %+v, %v", h, err)
	}
	// No command is not the same as an empty command.
	h, err = DecodeHello([]byte(`{"v":1,"tty":false}`))
	if err != nil || h.Command != nil {
		t.Fatalf("hello with no command = %+v, %v", h, err)
	}
	h, err = DecodeHello([]byte(`{"v":1,"command":""}`))
	if err != nil || h.Command == nil || *h.Command != "" {
		t.Fatalf("hello with an empty command = %+v, %v", h, err)
	}
	for _, bad := range []string{
		``,
		`null`,
		`{}`,
		`{"v":2}`,
		`{"v":0,"tty":true}`,
		`{"v":1,"user":"root"}`,
		`{"v":1,"env":{"LD_PRELOAD":"x"}}`,
		`{"v":1} {"v":1}`,
		`{"v":1}x`,
		`{"v":1,"tty":"yes"}`,
		`{"v":1,"cols":-1e400}`,
		`[1]`,
	} {
		if _, err := DecodeHello([]byte(bad)); !errors.Is(err, ErrFrame) {
			t.Errorf("hello %q was not refused: %v", bad, err)
		}
	}
}

func TestDecodeSizeAndResult(t *testing.T) {
	s, err := DecodeSize([]byte(`{"cols":100,"rows":30}`))
	if err != nil || s != (SizeMsg{Cols: 100, Rows: 30}) {
		t.Fatalf("size = %+v, %v", s, err)
	}
	if _, err := DecodeSize([]byte(`{"cols":70000,"rows":30}`)); err == nil {
		t.Fatal("a size that is not a uint16 was not refused")
	}
	if _, err := DecodeSize([]byte(`{"cols":1,"rows":1,"x":1}`)); err == nil {
		t.Fatal("an unknown field was not refused")
	}
	r, err := DecodeResult([]byte(`{"exit":0}`))
	if err != nil || r.Exit == nil || *r.Exit != 0 || r.Reason != "" {
		t.Fatalf("result = %+v, %v", r, err)
	}
	r, err = DecodeResult([]byte(`{"reason":"The website is stopped."}`))
	if err != nil || r.Exit != nil || r.Reason != "The website is stopped." {
		t.Fatalf("result = %+v, %v", r, err)
	}
}

func TestWriteResultCutsALongReason(t *testing.T) {
	code := 0
	for name, m := range map[string]ResultMsg{
		"short":      {Reason: "The website is stopped. Start it in the panel."},
		"exit":       {Exit: &code},
		"long":       {Reason: strings.Repeat("a", 5000)},
		"characters": {Reason: strings.Repeat("é€😀", 400)},
		"escapes":    {Reason: strings.Repeat("<\x01\"", 800)},
	} {
		t.Run(name, func(t *testing.T) {
			var buf bytes.Buffer
			if err := WriteResult(&buf, m); err != nil {
				t.Fatal(err)
			}
			kind, p, err := Read(&buf, MaxData)
			if err != nil || kind != Result {
				t.Fatalf("frame %q, %v", kind, err)
			}
			got, err := DecodeResult(p)
			if err != nil {
				t.Fatal(err)
			}
			if !utf8.ValidString(got.Reason) || (got.Exit == nil) != (m.Exit == nil) {
				t.Fatalf("result %+v", got)
			}
			if len(m.Reason) < 100 && got.Reason != m.Reason {
				t.Fatalf("a short reason changed: %q", got.Reason)
			}
			if len(m.Reason) > MaxMessage {
				prefix := strings.TrimSuffix(got.Reason, "…")
				if prefix == got.Reason || !strings.HasPrefix(m.Reason, prefix) || len(prefix) < MaxMessage/8 {
					t.Fatalf("the reason was not cut at its end: %q", got.Reason)
				}
			}
		})
	}
}

func FuzzRead(f *testing.F) {
	f.Add(frame(Input, 3, []byte("abc")), MaxData)
	f.Add(frame(Hello, 8, []byte(`{"v":1}`)), MaxHello)
	f.Add(frame(Result, 0xffffffff, nil), MaxData)
	f.Add([]byte{Output}, MaxData)
	f.Fuzz(func(t *testing.T, in []byte, max int) {
		kind, p, err := Read(bytes.NewReader(in), max)
		if err != nil {
			return
		}
		if len(p) > max || len(p) > limit(kind) || limit(kind) < 0 || len(p)+5 > len(in) {
			t.Fatalf("Read gave a frame %q of %d bytes, max %d", kind, len(p), max)
		}
		// A frame that Read accepts goes through Write unchanged.
		var buf bytes.Buffer
		if err := Write(&buf, kind, p); err != nil {
			t.Fatal(err)
		}
		if len(p) > 0 || limit(kind) != MaxData {
			if !bytes.Equal(buf.Bytes(), in[:5+len(p)]) {
				t.Fatalf("Write gave %q, want %q", buf.Bytes(), in[:5+len(p)])
			}
		}
	})
}

func FuzzDecodeHello(f *testing.F) {
	f.Add([]byte(`{"v":1,"command":"ls","tty":true,"term":"xterm","cols":80,"rows":24,"client":"192.0.2.1"}`))
	f.Add([]byte(`{"v":1}`))
	f.Add([]byte(`{"v":1,"command":null}`))
	f.Fuzz(func(t *testing.T, p []byte) {
		h, err := DecodeHello(p)
		if err != nil {
			return
		}
		if h.V != Version {
			t.Fatalf("version %d", h.V)
		}
		// A hello that DecodeHello accepts goes through JSON again with the same facts.
		b, err := json.Marshal(h)
		if err != nil {
			t.Fatal(err)
		}
		again, err := DecodeHello(b)
		if err != nil {
			t.Fatalf("%s: %v", b, err)
		}
		if (h.Command == nil) != (again.Command == nil) || (h.Command != nil && *h.Command != *again.Command && utf8.ValidString(*h.Command)) {
			t.Fatalf("the command changed: %+v, %+v", h, again)
		}
	})
}
