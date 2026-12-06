package logship

import (
	"context"
	"crypto/tls"
	"crypto/x509"
	"errors"
	"fmt"
	"net"
	"net/http"
	"net/netip"
	"strconv"
	"strings"
	"syscall"
	"time"

	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// The time limits of a connection to a destination.
const (
	dialTimeout = 10 * time.Second
	// sendTimeout is the longest time of one batch: the connection, TLS and the answer.
	sendTimeout = 30 * time.Second
)

// allowAddress checks each address that the agent connects to. The tests of this package
// replace it, so that they can use a server on 127.0.0.1. The agent always uses
// validate.PublicAddress.
var allowAddress = validate.PublicAddress

// testRoots are the certificate authorities of the tests. nil means the roots of the system.
var testRoots *x509.CertPool

// resolver finds the addresses of a host name.
var resolver = net.DefaultResolver

// dialPublic connects to a host and a port with TCP. It refuses a host with an address that is
// not public, also when the host has other addresses. It connects to the addresses that it
// checked, so that a second answer of the DNS cannot give a different address.
func dialPublic(ctx context.Context, host, port string) (net.Conn, error) {
	p, err := strconv.ParseUint(port, 10, 16)
	if err != nil || p == 0 {
		return nil, fmt.Errorf("the port %q is not valid", port)
	}
	var addrs []netip.Addr
	if ip, err := netip.ParseAddr(strings.Trim(host, "[]")); err == nil {
		addrs = []netip.Addr{ip}
	} else {
		addrs, err = resolver.LookupNetIP(ctx, "ip", host)
		if err != nil || len(addrs) == 0 {
			return nil, fmt.Errorf("the agent cannot find the address of %s", host)
		}
	}
	for _, ip := range addrs {
		if !allowAddress(ip) {
			return nil, fmt.Errorf("%s has the address %s, which is not a public address", host, ip.Unmap())
		}
	}
	dialer := &net.Dialer{Timeout: dialTimeout, Control: func(_, address string, _ syscall.RawConn) error {
		// A second check of the address of the connection itself.
		if ap, err := netip.ParseAddrPort(address); err != nil || !allowAddress(ap.Addr()) {
			return fmt.Errorf("the address %s is not a public address", address)
		}
		return nil
	}}
	var errs []error
	for _, ip := range addrs {
		conn, err := dialer.DialContext(ctx, "tcp", netip.AddrPortFrom(ip.Unmap(), uint16(p)).String())
		if err == nil {
			return conn, nil
		}
		errs = append(errs, err)
	}
	return nil, fmt.Errorf("the agent cannot connect to %s: %w", host, errors.Join(errs...))
}

// tlsConfig gives the TLS settings of a connection to a host: the roots of the system, and the
// host name for SNI and for the check of the certificate.
func tlsConfig(host string) *tls.Config {
	return &tls.Config{ServerName: strings.Trim(host, "[]"), RootCAs: testRoots, MinVersion: tls.VersionTLS12}
}

// newHTTPClient gives the HTTP client of one destination. It connects only to public
// addresses (dialPublic), it uses no proxy, and it does not follow a redirect: a redirect could
// send the credentials to a different host.
func newHTTPClient() *http.Client {
	tr := &http.Transport{
		Proxy: nil,
		DialContext: func(ctx context.Context, _, address string) (net.Conn, error) {
			host, port, err := net.SplitHostPort(address)
			if err != nil {
				return nil, err
			}
			return dialPublic(ctx, host, port)
		},
		TLSClientConfig:       &tls.Config{RootCAs: testRoots, MinVersion: tls.VersionTLS12},
		TLSHandshakeTimeout:   dialTimeout,
		ResponseHeaderTimeout: sendTimeout,
		ForceAttemptHTTP2:     true,
		MaxIdleConnsPerHost:   2,
		IdleConnTimeout:       90 * time.Second,
	}
	return &http.Client{Transport: tr, Timeout: sendTimeout, CheckRedirect: func(*http.Request, []*http.Request) error {
		return http.ErrUseLastResponse
	}}
}
