package feature_test

import (
	"errors"
	"fmt"
	"net/http"
	"net/http/httptest"
	"net/netip"
	"net/url"
	"strconv"
	"strings"
	"sync/atomic"
	"testing"

	"app/support/fetch"
	"app/tests"
)

// Real sockets: the connect-time check is what stops a name that resolves to loopback.
// "localhost." (trailing dot) gets past the host-name check on purpose...
func TestANameThatResolvesToLoopbackIsStoppedBeforeConnecting(t *testing.T) {
	client := tests.New(t)
	var hits atomic.Int32
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		hits.Add(1)
		fmt.Fprint(w, "internal secret")
	}))
	defer server.Close()
	port := portOf(server)

	fetcher := servicesOf(client).Fetcher
	fetcher.Policy.Ports = append(fetcher.Policy.Ports, port)

	_, err := fetcher.Get(client.Context(), fmt.Sprintf("http://localhost.:%d/", port), "*/*")

	if !errors.Is(err, fetch.ErrBlocked) {
		t.Fatalf("got %v, want ErrBlocked", err)
	}
	if hits.Load() != 0 {
		t.Fatal("the internal server received a request")
	}
}

func TestABigPageIsCutAtTheLimitAndStillRead(t *testing.T) {
	client := tests.New(t)
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		w.Header().Set("Content-Type", "text/html")
		fmt.Fprint(w, "<title>Big</title>"+strings.Repeat("x", 5_000_000))
	}))
	defer server.Close()

	// Trust loopback here only, to have a server to talk to...
	fetcher := servicesOf(client).Fetcher
	fetcher.Policy.Ports = []int{portOf(server)}
	fetcher.Policy.Trusted = []netip.Addr{netip.MustParseAddr("127.0.0.1")}
	fetcher.Policy.MaxBytes = 100_000
	t.Setenv("HTTP_PROXY", "http://127.0.0.1:9") // must be ignored...

	page, err := fetcher.Get(client.Context(), server.URL, "*/*")
	if err != nil {
		t.Fatal(err)
	}
	if len(page.Body) != 100_000 || !strings.HasPrefix(string(page.Body), "<title>Big</title>") {
		t.Fatalf("got %d bytes", len(page.Body))
	}
}

func portOf(server *httptest.Server) int {
	u, _ := url.Parse(server.URL)
	port, _ := strconv.Atoi(u.Port())

	return port
}
