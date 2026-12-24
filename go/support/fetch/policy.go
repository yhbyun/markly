// Package fetch gets user-supplied URLs without letting them reach internal addresses (SSRF)...
package fetch

import (
	"errors"
	"fmt"
	"net"
	"net/netip"
	"net/url"
	"slices"
	"strconv"
	"strings"
	"time"
)

var (
	// ErrBlocked: the URL, or an address it resolved to, may not be fetched...
	ErrBlocked = errors.New("blocked")
	// ErrFailed: the page could not be fetched (timeout, error status, too many redirects)...
	ErrFailed = errors.New("fetch failed")
)

// The same ranges as the PHP and Rust versions...
var blocked = func() []netip.Prefix {
	var prefixes []netip.Prefix
	for _, cidr := range []string{
		"0.0.0.0/8", "10.0.0.0/8", "100.64.0.0/10", "127.0.0.0/8", "169.254.0.0/16", "172.16.0.0/12",
		"192.0.0.0/24", "192.0.2.0/24", "192.88.99.0/24", "192.168.0.0/16", "198.18.0.0/15",
		"198.51.100.0/24", "203.0.113.0/24", "224.0.0.0/4", "240.0.0.0/4",
		"::/96", "::ffff:0:0/96", "64:ff9b::/96", "64:ff9b:1::/48", "100::/64", "2001::/23",
		"2001:db8::/32", "2002::/16", "3fff::/20", "fc00::/7", "fe80::/10", "fec0::/10", "ff00::/8",
	} {
		prefixes = append(prefixes, netip.MustParsePrefix(cidr))
	}

	return prefixes
}()

type Policy struct {
	Ports []int
	// Addresses allowed even inside the blocked ranges. Empty in production; tests use it...
	Trusted      []netip.Addr
	Timeout      time.Duration
	MaxBytes     int64
	MaxRedirects int
	UserAgent    string
}

func DefaultPolicy() Policy {
	return Policy{
		Ports:        []int{80, 443, 8080, 8443},
		Timeout:      5 * time.Second,
		MaxBytes:     2 << 20,
		MaxRedirects: 3,
		UserAgent:    "Mozilla/5.0 (compatible; MarklyBot/1.0; +bookmark metadata fetcher)",
	}
}

func (p Policy) BlockedIP(ip netip.Addr) bool {
	if slices.Contains(p.Trusted, ip.Unmap()) || slices.Contains(p.Trusted, ip) {
		return false
	}
	for _, prefix := range blocked {
		if prefix.Contains(ip) || prefix.Contains(ip.Unmap()) {
			return true
		}
	}

	return false
}

// CheckURL checks scheme, credentials, port and IP literals. Host names are checked again at
// connect time, against the address they actually resolved to...
func (p Policy) CheckURL(raw string) (*url.URL, error) {
	u, err := url.Parse(raw)
	if err != nil || (u.Scheme != "http" && u.Scheme != "https") {
		return nil, fmt.Errorf("%w: only http(s) URLs", ErrBlocked)
	}
	if u.User != nil {
		return nil, fmt.Errorf("%w: credentials in the URL", ErrBlocked)
	}

	port := map[string]int{"http": 80, "https": 443}[u.Scheme]
	if u.Port() != "" {
		port, _ = strconv.Atoi(u.Port())
	}
	if !slices.Contains(p.Ports, port) {
		return nil, fmt.Errorf("%w: port %d", ErrBlocked, port)
	}

	host := strings.ToLower(u.Hostname())
	if host == "" || host == "localhost" || strings.HasSuffix(host, ".localhost") {
		return nil, fmt.Errorf("%w: host %q", ErrBlocked, host)
	}
	if ip, err := netip.ParseAddr(host); err == nil && p.BlockedIP(ip) {
		return nil, fmt.Errorf("%w: address %s", ErrBlocked, ip)
	}
	// Spellings that some resolvers read as an IPv4 address: 2130706433, 0x7f.1...
	if net.ParseIP(host) == nil && looksNumeric(host) {
		return nil, fmt.Errorf("%w: host %q", ErrBlocked, host)
	}

	return u, nil
}

func looksNumeric(host string) bool {
	last := host[strings.LastIndex(host, ".")+1:]
	if last == "" {
		return false
	}
	if strings.HasPrefix(last, "0x") {
		return true
	}
	_, err := strconv.Atoi(last)

	return err == nil
}
