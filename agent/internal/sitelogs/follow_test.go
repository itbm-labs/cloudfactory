package sitelogs

import (
	"bytes"
	"context"
	"encoding/json"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"sync"
	"testing"
	"time"
)

// followed is the output of Follow, safe for two goroutines.
type followed struct {
	mu  sync.Mutex
	buf bytes.Buffer
}

func (f *followed) Write(p []byte) (int, error) {
	f.mu.Lock()
	defer f.mu.Unlock()
	return f.buf.Write(p)
}

func (f *followed) texts(t *testing.T) []string {
	t.Helper()
	f.mu.Lock()
	defer f.mu.Unlock()
	var out []string
	for _, l := range strings.Split(strings.TrimSpace(f.buf.String()), "\n") {
		if l == "" {
			continue
		}
		var v Followed
		if err := json.Unmarshal([]byte(l), &v); err != nil {
			t.Fatalf("line %q: %v", l, err)
		}
		out = append(out, v.Source+":"+v.Text)
	}
	return out
}

// follow starts Follow on path, and stops it at the end of the test.
func follow(t *testing.T, path string) *followed {
	t.Helper()
	out := &followed{}
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan error, 1)
	go func() { done <- Follow(ctx, path, 5*time.Millisecond, out) }()
	t.Cleanup(func() {
		cancel()
		if err := <-done; err != nil {
			t.Errorf("follow: %v", err)
		}
	})
	return out
}

func appendLines(t *testing.T, path string, lines ...string) {
	t.Helper()
	f, err := os.OpenFile(path, os.O_APPEND|os.O_CREATE|os.O_WRONLY, 0o600)
	if err != nil {
		t.Fatal(err)
	}
	defer f.Close()
	for _, l := range lines {
		if _, err := f.WriteString(l); err != nil {
			t.Fatal(err)
		}
	}
}

func waitTexts(t *testing.T, out *followed, want ...string) {
	t.Helper()
	var got []string
	for range 400 {
		if got = out.texts(t); len(got) >= len(want) {
			break
		}
		time.Sleep(5 * time.Millisecond)
	}
	if !slices.Equal(got, want) {
		t.Fatalf("lines:\n got %q\nwant %q", got, want)
	}
}

// settle waits for some reads of the file.
func settle() { time.Sleep(30 * time.Millisecond) }

func TestFollowStartsAtTheEndOfTheFile(t *testing.T) {
	path := filepath.Join(t.TempDir(), "containers.log")
	appendLines(t, path, "2026-11-29T10:00:00.000000001Z stdout F old\n")
	out := follow(t, path)
	settle()
	appendLines(t, path,
		"2026-11-29T10:00:01Z stdout F new\n",
		"not a line of a container\n",
		"2026-11-29T10:00:02Z stderr F error \x1b[31mred\n",
		// A line with no end is not complete yet.
		"2026-11-29T10:00:03Z stdout F par",
	)
	waitTexts(t, out, "output:new", "error:error �[31mred")
	appendLines(t, path, "tial\n")
	waitTexts(t, out, "output:new", "error:error �[31mred", "output:partial")
}

func TestFollowJoinsThePartsOfALongLine(t *testing.T) {
	path := filepath.Join(t.TempDir(), "containers.log")
	appendLines(t, path)
	out := follow(t, path)
	settle()
	appendLines(t, path,
		"2026-11-29T10:00:00Z stdout P first ",
		"part \n2026-11-29T10:00:00Z stderr F an error between the parts\n",
		"2026-11-29T10:00:00Z stdout P second \n",
		"2026-11-29T10:00:00Z stdout F last\n",
	)
	waitTexts(t, out, "error:an error between the parts", "output:first part second last")
}

func TestFollowDropsALineThatIsTooLong(t *testing.T) {
	path := filepath.Join(t.TempDir(), "containers.log")
	appendLines(t, path)
	out := follow(t, path)
	settle()
	appendLines(t, path,
		"2026-11-29T10:00:00Z stdout F "+strings.Repeat("x", followLine+1)+"\n",
		"2026-11-29T10:00:01Z stdout F short\n",
	)
	waitTexts(t, out, "output:short")
}

func TestFollowReadsTheNewFileAfterARotation(t *testing.T) {
	dir := t.TempDir()
	path := filepath.Join(dir, "containers.log")
	appendLines(t, path, "2026-11-29T10:00:00Z stdout F before the start\n")
	out := follow(t, path)
	settle()
	appendLines(t, path, "2026-11-29T10:00:01Z stdout F one\n")
	waitTexts(t, out, "output:one")
	// Podman renames the full file and starts a new file. The last line of the old file and all
	// lines of the new file come.
	appendLines(t, path, "2026-11-29T10:00:02Z stdout F two\n")
	if err := os.Rename(path, path+".1"); err != nil {
		t.Fatal(err)
	}
	appendLines(t, path, "2026-11-29T10:00:03Z stdout F three\n")
	waitTexts(t, out, "output:one", "output:two", "output:three")
}

func TestFollowStartsAgainAfterATruncation(t *testing.T) {
	path := filepath.Join(t.TempDir(), "containers.log")
	appendLines(t, path, "2026-11-29T10:00:00Z stdout F before the start of the follower\n")
	out := follow(t, path)
	settle()
	if err := os.Truncate(path, 0); err != nil {
		t.Fatal(err)
	}
	settle()
	appendLines(t, path, "2026-11-29T10:00:01Z stdout F after\n")
	waitTexts(t, out, "output:after")
}

func TestFollowWaitsForAFileThatIsNotThere(t *testing.T) {
	path := filepath.Join(t.TempDir(), "containers.log")
	out := follow(t, path)
	settle()
	// The website starts later. Its first file is new from its first line.
	appendLines(t, path, "2026-11-29T10:00:00Z stdout F first\n")
	waitTexts(t, out, "output:first")
}

func TestFollowRefusesAFileThatIsNotRegular(t *testing.T) {
	dir := t.TempDir()
	if err := Follow(context.Background(), dir, time.Millisecond, &followed{}); err == nil {
		t.Error("a directory is accepted")
	}
}

func TestTheReceiverGivesEachEntryToTheTaps(t *testing.T) {
	var got []string
	r := &Receiver{Store: &Store{Dir: t.TempDir()}, Taps: []func(string, Access){func(site string, a Access) {
		got = append(got, site+" "+a.URI)
	}}}
	r.Receive(caddyLine(time.Now(), "GET", "/first", 200, "203.0.113.7"))
	r.Receive([]byte("not json"))
	r.Receive(caddyLine(time.Now(), "GET", "/second", 200, "203.0.113.7"))
	if !slices.Equal(got, []string{site + " /first", site + " /second"}) {
		t.Errorf("taps = %v", got)
	}
}
