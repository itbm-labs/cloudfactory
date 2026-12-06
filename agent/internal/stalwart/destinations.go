package stalwart

import (
	"context"
	"slices"
	"strings"
)

// Destinations gives the destinations of all aliases and forwarders of the mail server (the
// addresses of SetAddress), by the address of each alias and forwarder, in lower case. The
// delivery log uses them: the sender of a message does not see the destinations of a
// forwarder of a different customer (maillogs.Query.Forwarded).
func (c *Client) Destinations(ctx context.Context) (map[string][]string, error) {
	ids, err := c.query(ctx, "x:MailingList", nil)
	if err != nil {
		return nil, err
	}
	out := map[string][]string{}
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
