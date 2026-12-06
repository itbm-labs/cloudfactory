package validate

import (
	"errors"
	"fmt"
	"slices"
	"strings"
)

// DNSServiceBinding checks the value of an HTTPS or SVCB record and its priority (the
// SvcPriority). The rule "dnsSvcb" checks the form of the value. This function checks the rest,
// as the panel does (App\Services\Dns\ServiceBinding), with the cases of
// schema/dns-record-vectors.json:
//
//   - the target is "." or a host name that the rule "dnsHost" accepts;
//   - the priority 0 (AliasMode) has a target and no SvcParams;
//   - each key is in the value one time;
//   - "mandatory" names only other keys of the value, each one time;
//   - "no-default-alpn" comes with "alpn";
//   - each address of "ipv6hint" agrees with the rule "ipv6".
//
// The keys can be in any order. The panel sends them in the order of their numbers, and the DNS
// server also puts them in that order.
func DNSServiceBinding(priority int, value string) error {
	if priority < 0 || priority > 65535 {
		return fmt.Errorf("the priority %d of the HTTPS or SVCB record is not from 0 to 65535", priority)
	}
	if err := DNSSvcb(value); err != nil {
		return err
	}
	parts := strings.Split(value, " ")
	if parts[0] != "." {
		if err := DNSHost(parts[0]); err != nil {
			return err
		}
	}
	params := parts[1:]
	if priority == 0 && len(params) > 0 {
		return errors.New("an HTTPS or SVCB record with the priority 0 (alias mode) has no SvcParams")
	}
	values := map[string]string{}
	for _, p := range params {
		key, v, _ := strings.Cut(p, "=")
		if _, ok := values[key]; ok {
			return fmt.Errorf("the SvcParam %s is in the value more than one time", key)
		}
		values[key] = v
	}
	if list, ok := values["mandatory"]; ok {
		var seen []string
		for _, key := range strings.Split(list, ",") {
			if _, present := values[key]; !present || key == "mandatory" || slices.Contains(seen, key) {
				return fmt.Errorf("the SvcParam mandatory names %s, which is not one other key of the value", key)
			}
			seen = append(seen, key)
		}
	}
	if _, ok := values["no-default-alpn"]; ok {
		if _, alpn := values["alpn"]; !alpn {
			return errors.New("the SvcParam no-default-alpn needs alpn in the same record")
		}
	}
	if list, ok := values["ipv6hint"]; ok {
		for _, address := range strings.Split(list, ",") {
			if err := IPv6(address); err != nil {
				return err
			}
		}
	}
	return nil
}
