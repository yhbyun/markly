package screenshot

import (
	"bufio"
	"context"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/netip"
	"slices"
	"strconv"
	"strings"
	"sync"
	"sync/atomic"
	"syscall"
	"time"

	"app/support/fetch"
)

// proxy is the only way out for the screenshot browser: Chromium runs with --proxy-server pointing
// here, and every connection the page opens (page, images, scripts, redirects) is checked against
// the fetch policy before the proxy connects for it. One proxy per screenshot, in the worker's own
// process: a goroutine per connection, where PHP needs a separate process...
type proxy struct {
	policy   fetch.Policy
	listener net.Listener
	budget   int64
	used     atomic.Int64
	exceeded atomic.Bool
	sockets  chan struct{}

	mu      sync.Mutex
	conns   map[net.Conn]struct{}
	blocked map[string]bool
}

var hopByHop = []string{"Connection", "Keep-Alive", "Proxy-Connection", "Proxy-Authorization", "Proxy-Authenticate", "Te", "Trailer", "Transfer-Encoding", "Upgrade"}

func startProxy(policy fetch.Policy, budget int64, maxSockets int) (*proxy, error) {
	listener, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		return nil, err
	}

	p := &proxy{
		policy:   policy,
		listener: listener,
		budget:   budget,
		sockets:  make(chan struct{}, maxSockets),
		conns:    map[net.Conn]struct{}{},
		blocked:  map[string]bool{},
	}
	go p.serve()

	return p, nil
}

func (p *proxy) port() int {
	return p.listener.Addr().(*net.TCPAddr).Port
}

func (p *proxy) wasBlocked(host string) bool {
	p.mu.Lock()
	defer p.mu.Unlock()

	return p.blocked[strings.ToLower(host)]
}

func (p *proxy) close() {
	p.listener.Close()
	p.mu.Lock()
	defer p.mu.Unlock()
	for conn := range p.conns {
		conn.Close()
	}
}

func (p *proxy) serve() {
	for {
		client, err := p.listener.Accept()
		if err != nil {
			return
		}
		select {
		case p.sockets <- struct{}{}:
			go func() {
				defer func() { <-p.sockets }()
				p.handle(client)
			}()
		default:
			client.Close()
		}
	}
}

func (p *proxy) handle(client net.Conn) {
	p.track(client)
	defer p.untrack(client)

	reader := bufio.NewReader(client)
	req, err := http.ReadRequest(reader)
	if err != nil {
		return
	}

	if req.Method == http.MethodConnect {
		host, port, err := net.SplitHostPort(req.Host)
		if err != nil {
			reply(client, "400 Bad Request")
			return
		}
		upstream, ok := p.connect(client, host, port)
		if !ok {
			return
		}
		defer p.untrack(upstream)
		io.WriteString(client, "HTTP/1.1 200 Connection Established\r\n\r\n")
		p.pipe(client, reader, upstream)

		return
	}

	if req.URL.Scheme != "http" || req.URL.Host == "" {
		reply(client, "400 Bad Request")
		return
	}
	port := req.URL.Port()
	if port == "" {
		port = "80"
	}
	upstream, ok := p.connect(client, req.URL.Hostname(), port)
	if !ok {
		return
	}
	defer p.untrack(upstream)

	for _, name := range hopByHop {
		req.Header.Del(name)
	}
	req.Header.Set("Connection", "close")
	req.RequestURI = ""
	if err := req.Write(upstream); err != nil {
		return
	}
	p.pipe(client, reader, upstream)
}

// connect checks the target and connects to an address it checked...
func (p *proxy) connect(client net.Conn, host, portText string) (net.Conn, bool) {
	upstream, err := p.dial(host, portText)
	if errors.Is(err, fetch.ErrBlocked) {
		p.mu.Lock()
		p.blocked[strings.ToLower(strings.TrimSuffix(host, "."))] = true
		p.mu.Unlock()
		reply(client, "403 Forbidden")

		return nil, false
	}
	if err != nil {
		reply(client, "502 Bad Gateway")

		return nil, false
	}
	p.track(upstream)

	return upstream, true
}

// dial refuses a name if any of its addresses is blocked, and checks the address again at connect...
func (p *proxy) dial(host, portText string) (net.Conn, error) {
	port, _ := strconv.Atoi(portText)
	if !slices.Contains(p.policy.Ports, port) {
		return nil, fmt.Errorf("%w: port %d", fetch.ErrBlocked, port)
	}
	name := strings.ToLower(strings.TrimSuffix(host, "."))
	if name == "localhost" || strings.HasSuffix(name, ".localhost") {
		return nil, fmt.Errorf("%w: %s", fetch.ErrBlocked, name)
	}

	ctx, cancel := context.WithTimeout(context.Background(), 10*time.Second)
	defer cancel()

	var addrs []netip.Addr
	if ip, err := netip.ParseAddr(name); err == nil {
		addrs = []netip.Addr{ip}
	} else if addrs, err = net.DefaultResolver.LookupNetIP(ctx, "ip", name); err != nil {
		return nil, err
	}
	if len(addrs) == 0 || slices.ContainsFunc(addrs, p.policy.BlockedIP) {
		return nil, fmt.Errorf("%w: %s", fetch.ErrBlocked, name)
	}

	dialer := net.Dialer{Control: func(_, address string, _ syscall.RawConn) error {
		ap, err := netip.ParseAddrPort(address)
		if err != nil || p.policy.BlockedIP(ap.Addr()) {
			return fmt.Errorf("%w: %s", fetch.ErrBlocked, address)
		}

		return nil
	}}

	return dialer.DialContext(ctx, "tcp", netip.AddrPortFrom(addrs[0], uint16(port)).String())
}

// pipe copies both ways until either side closes, counting every byte against the budget...
func (p *proxy) pipe(client net.Conn, fromClient io.Reader, upstream net.Conn) {
	done := make(chan struct{}, 2)
	copyCounted := func(dst net.Conn, src io.Reader) {
		io.Copy(dst, &counted{src, p})
		dst.Close()
		done <- struct{}{}
	}
	go copyCounted(upstream, fromClient)
	go copyCounted(client, upstream)
	<-done
	<-done
}

type counted struct {
	r io.Reader
	p *proxy
}

func (c *counted) Read(b []byte) (int, error) {
	n, err := c.r.Read(b)
	if c.p.used.Add(int64(n)) > c.p.budget {
		if !c.p.exceeded.Swap(true) {
			go c.p.close()
		}

		return n, io.EOF
	}

	return n, err
}

func (p *proxy) track(conn net.Conn) {
	p.mu.Lock()
	p.conns[conn] = struct{}{}
	p.mu.Unlock()
}

func (p *proxy) untrack(conn net.Conn) {
	conn.Close()
	p.mu.Lock()
	delete(p.conns, conn)
	p.mu.Unlock()
}

func reply(client net.Conn, status string) {
	io.WriteString(client, "HTTP/1.1 "+status+"\r\nContent-Length: 0\r\nConnection: close\r\n\r\n")
}
