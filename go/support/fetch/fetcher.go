package fetch

import (
	"context"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/netip"
	"net/url"
	"slices"
	"strings"
	"syscall"

	"go.laravel.com/httpclient"
)

type Result struct {
	// URL is where the page was found, after redirects...
	URL         *url.URL
	ContentType string
	// Body holds at most Policy.MaxBytes bytes...
	Body []byte
}

// Fetcher sends through Laravel's HTTP client, so tests fake it like any other request.
//
// The address check is a net.Dialer Control function: it runs on the resolved address right
// before connect, so a public name that resolves to 127.0.0.1 is caught, and with it DNS
// rebinding. Redirects are followed by hand so every hop is checked; proxies from the
// environment are off; the body is streamed and cut at MaxBytes...
type Fetcher struct {
	Policy Policy
	client *httpclient.Client
}

func New(policy Policy) *Fetcher {
	f := &Fetcher{Policy: policy}
	// No ConnectTimeout here: it swaps any Transport for the shared pool, which would drop the
	// address check without a word. The dialer below has its own connect timeout...
	f.client = httpclient.Transport(f.transport()).
		CheckRedirect(func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }).
		Timeout(policy.Timeout).
		UserAgent(policy.UserAgent)

	return f
}

func (f *Fetcher) Get(ctx context.Context, raw, accept string) (Result, error) {
	u, err := f.Policy.CheckURL(raw)
	if err != nil {
		return Result{}, err
	}

	for hop := 0; ; hop++ {
		res, err := f.client.Accept(accept).Stream(ctx, http.MethodGet, u.String())
		if err != nil {
			if errors.Is(err, ErrBlocked) {
				return Result{}, err
			}

			return Result{}, fmt.Errorf("%w: %w", ErrFailed, err)
		}

		location := res.Header.Get("Location")
		if res.StatusCode >= 300 && res.StatusCode < 400 && location != "" {
			res.Body.Close()
			if hop >= f.Policy.MaxRedirects {
				return Result{}, fmt.Errorf("%w: too many redirects", ErrFailed)
			}
			next, err := u.Parse(location)
			if err != nil {
				return Result{}, fmt.Errorf("%w: bad redirect", ErrFailed)
			}
			if u, err = f.Policy.CheckURL(next.String()); err != nil {
				return Result{}, err
			}

			continue
		}

		if res.StatusCode < 200 || res.StatusCode >= 300 {
			res.Body.Close()

			return Result{}, fmt.Errorf("%w: upstream responded with %d", ErrFailed, res.StatusCode)
		}

		body, err := io.ReadAll(io.LimitReader(res.Body, f.Policy.MaxBytes))
		res.Body.Close()
		if err != nil {
			return Result{}, fmt.Errorf("%w: %w", ErrFailed, err)
		}

		return Result{URL: u, ContentType: strings.ToLower(res.Header.Get("Content-Type")), Body: body}, nil
	}
}

func (f *Fetcher) transport() *http.Transport {
	dialer := &net.Dialer{
		Timeout: f.Policy.Timeout,
		Control: func(_, address string, _ syscall.RawConn) error {
			ap, err := netip.ParseAddrPort(address)
			if err != nil || f.Policy.BlockedIP(ap.Addr()) || !slices.Contains(f.Policy.Ports, int(ap.Port())) {
				return fmt.Errorf("%w: address %s", ErrBlocked, address)
			}

			return nil
		},
	}

	t := http.DefaultTransport.(*http.Transport).Clone()
	t.Proxy = nil
	t.DialContext = dialer.DialContext

	return t
}
