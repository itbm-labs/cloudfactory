package packs

import (
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"unicode/utf8"
)

// MaxDepth is the largest number of levels of objects and lists in a manifest. The panel
// reads a manifest with the same limit.
const MaxDepth = 16

// checkJSON checks the rules of the JSON text of a manifest that encoding/json does not check:
// the text is UTF-8, a \u escape is not half of a surrogate pair, and the objects and the lists
// have at most MaxDepth levels. json.Unmarshal reads a bad escape as U+FFFD. The panel refuses
// these manifests, so the agent refuses them too. The checks are for the whole text, also for a
// key that is in an object two times. Text that is not JSON is for Parse to refuse.
func checkJSON(raw []byte) error {
	if !utf8.Valid(raw) {
		return errors.New("the manifest is not UTF-8")
	}
	if err := checkEscapes(raw); err != nil {
		return err
	}
	depth := 0
	dec := json.NewDecoder(bytes.NewReader(raw))
	for {
		tok, err := dec.Token()
		if err != nil {
			// The end of the text, or text that is not JSON.
			return nil
		}
		switch tok {
		case json.Delim('{'), json.Delim('['):
			if depth++; depth > MaxDepth {
				return fmt.Errorf("the manifest has more than %d levels of objects and lists", MaxDepth)
			}
		case json.Delim('}'), json.Delim(']'):
			depth--
		}
	}
}

// checkEscapes refuses a \u escape of half of a surrogate pair that has no other half.
func checkEscapes(raw []byte) error {
	in := false
	// high is true after a \u escape of a high surrogate.
	high := false
	for i := 0; i < len(raw); i++ {
		c := raw[i]
		if !in {
			in = c == '"'
			continue
		}
		switch {
		case c == '"':
			in = false
		case c == '\\' && i+1 < len(raw) && raw[i+1] == 'u' && i+6 <= len(raw):
			var r rune
			if _, err := fmt.Sscanf(string(raw[i+2:i+6]), "%04x", &r); err != nil {
				return nil
			}
			i += 5
			switch {
			case r >= 0xd800 && r < 0xdc00:
				if high {
					return errors.New("the manifest has half of a surrogate pair in a \\u escape")
				}
				high = true
				continue
			case r >= 0xdc00 && r < 0xe000:
				if !high {
					return errors.New("the manifest has half of a surrogate pair in a \\u escape")
				}
				high = false
				continue
			}
		case c == '\\':
			i++
		}
		if high {
			return errors.New("the manifest has half of a surrogate pair in a \\u escape")
		}
	}
	return nil
}
