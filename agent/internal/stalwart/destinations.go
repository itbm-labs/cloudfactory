package stalwart

import (
	"context"
	"slices"
	"strings"
)

// Destinations gives the destinations of all aliases and forwarders of the mail server (the
// addresses of SetAddress), by the address of each alias and forwarder, in lower case. The
// catch-all address of a domain is the destination of "@" and the domain. The delivery log
// uses them: the sender of a message does not see the destinations of a forwarder of a
// different customer (maillogs.Query.Forwarded), and sees only the domain of the catch-all
// address of a different customer (maillogs.Query.CatchAll).
func (c *Client) Destinations(ctx context.Context) (map[string][]string, error) {
	out := map[string][]string{}
	// A get with no IDs gives at most 500 objects.
	ids, err := c.query(ctx, "x:Domain", nil)
	if err != nil {
		return nil, err
	}
	for len(ids) > 0 {
		n := min(len(ids), 500)
		domains, err := c.get(ctx, "x:Domain", ids[:n], "name", "catchAllAddress")
		if err != nil {
			return nil, err
		}
		for _, d := range domains {
			name, _ := d["name"].(string)
			if catchAll, _ := d["catchAllAddress"].(string); name != "" && catchAll != "" {
				out["@"+strings.ToLower(name)] = []string{strings.ToLower(catchAll)}
			}
		}
		ids = ids[n:]
	}
	ids, err = c.query(ctx, "x:MailingList", nil)
	if err != nil {
		return nil, err
	}
	for len(ids) > 0 {
		n := min(len(ids), 500)
		lists, err := c.get(ctx, "x:MailingList", ids[:n], "emailAddress", "recipients")
		if err != nil {
			return nil, err
		}
		for _, l := range lists {
			address, _ := l["emailAddress"].(string)
			recipients, _ := l["recipients"].(object)
			if address == "" {
				continue
			}
			address = strings.ToLower(address)
			for r := range recipients {
				out[address] = append(out[address], strings.ToLower(r))
			}
			slices.Sort(out[address])
		}
		ids = ids[n:]
	}
	return out, nil
}
