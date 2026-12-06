package stalwart

import (
	"context"
	"encoding/json"
	"reflect"
)

// The time limits of the virus scan, in milliseconds. dataTimeout is the longest wait for each
// answer of the scanner. The scanner must answer in less time (images/scan/clamav-milter.conf),
// so that a slow scan gives a clear temporary failure.
const (
	milterCommandTimeout = 30000
	milterDataTimeout    = 60000
)

// virusScan gives the milter object of the virus scan at host:port. The mail server sends each
// message from the internet to it at DATA: a message from a sender that did not sign in, as for
// the spam filter. The mail server runs it after the spam filter, so a message that the spam
// filter refuses is not scanned. When the scanner does not answer, the mail server answers
// "451 4.3.5" and the sender tries again later (tempFailOnError).
func virusScan(host string, port int) object {
	return object{
		"host":            host,
		"port":            port,
		"stages":          object{"data": true},
		"enable":          object{"match": object{"0": object{"if": spamFilterOn, "then": "true"}}, "else": "false"},
		"tempFailOnError": true,
		"protocolVersion": "v6",
		"useTls":          false,
		"commandTimeout":  milterCommandTimeout,
		"dataTimeout":     milterDataTimeout,
	}
}

// SetVirusScan adds the milter of the virus scanner at host:port to the mail server, or with
// enable false, removes it. A milter object has no name, so the agent finds its milter by the
// host and the port. The mail server applies a change only after a reload of its settings.
func (c *Client) SetVirusScan(ctx context.Context, host string, port int, enable bool) error {
	milters, err := c.get(ctx, "x:MtaMilter", nil)
	if err != nil {
		return err
	}
	want := virusScan(host, port)
	keep := ""
	same := false
	var others []string
	for _, m := range milters {
		id, _ := m["id"].(string)
		if m["host"] != host || !samePort(m["port"], port) {
			continue
		}
		if enable && keep == "" {
			keep, same = id, hasFields(m, want)
			continue
		}
		others = append(others, id)
	}
	changed := len(others) > 0
	if err := c.destroy(ctx, "x:MtaMilter", others...); err != nil {
		return err
	}
	switch {
	case enable && keep == "":
		if _, err := c.create(ctx, "x:MtaMilter", want); err != nil {
			return err
		}
		changed = true
	case enable && !same:
		if err := c.update(ctx, "x:MtaMilter", keep, want); err != nil {
			return err
		}
		changed = true
	}
	if !changed {
		return nil
	}
	return c.reload(ctx, "ReloadSettings")
}

// samePort compares a port from the management API (a JSON number) with a port.
func samePort(v any, port int) bool {
	f, ok := v.(float64)
	return ok && f == float64(port)
}

// hasFields reports whether the object has each field of want with the same value. The values
// go through JSON, as the values from the management API.
func hasFields(have, want object) bool {
	b, err := json.Marshal(want)
	if err != nil {
		return false
	}
	var w object
	if err := json.Unmarshal(b, &w); err != nil {
		return false
	}
	for k, v := range w {
		if !reflect.DeepEqual(have[k], v) {
			return false
		}
	}
	return true
}
