package fetch

import (
	"errors"
	"net/netip"
	"testing"
)

func TestInternalAddressesAreBlocked(t *testing.T) {
	policy := DefaultPolicy()
	for _, ip := range []string{"127.0.0.1", "10.1.2.3", "172.16.0.1", "192.168.1.1", "169.254.169.254", "100.64.0.1", "0.0.0.0", "::1", "::ffff:127.0.0.1", "fd00::1", "fe80::1"} {
		if !policy.BlockedIP(netip.MustParseAddr(ip)) {
			t.Errorf("%s should be blocked", ip)
		}
	}
	for _, ip := range []string{"93.184.215.14", "8.8.8.8", "2606:4700::6810:84e5"} {
		if policy.BlockedIP(netip.MustParseAddr(ip)) {
			t.Errorf("%s should be allowed", ip)
		}
	}
}

func TestUnfetchableURLsAreRejected(t *testing.T) {
	policy := DefaultPolicy()
	for _, raw := range []string{
		"ftp://example.com/", "file:///etc/passwd", "http://user:pass@example.com/", "http://example.com:22/",
		"http://127.0.0.1/", "http://[::1]/", "http://[::ffff:127.0.0.1]/", "http://169.254.169.254/latest/",
		"http://localhost/", "http://app.localhost/", "http://2130706433/", "http://0x7f.1/",
	} {
		if _, err := policy.CheckURL(raw); !errors.Is(err, ErrBlocked) {
			t.Errorf("%s: got %v, want ErrBlocked", raw, err)
		}
	}
	for _, raw := range []string{"https://example.com/a", "http://example.com:8080/"} {
		if _, err := policy.CheckURL(raw); err != nil {
			t.Errorf("%s: %v", raw, err)
		}
	}
}
