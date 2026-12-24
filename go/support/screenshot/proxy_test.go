package screenshot

import (
	"bufio"
	"fmt"
	"net"
	"strings"
	"testing"

	"app/support/fetch"
)

func TestTheProxyRefusesInternalTargetsAndRemembersThem(t *testing.T) {
	p, err := startProxy(fetch.DefaultPolicy(), 1<<20, 8)
	if err != nil {
		t.Fatal(err)
	}
	defer p.close()

	for _, request := range []string{
		"CONNECT 127.0.0.1:443 HTTP/1.1\r\nHost: 127.0.0.1:443\r\n\r\n",
		"CONNECT localhost:443 HTTP/1.1\r\nHost: localhost:443\r\n\r\n",
		"CONNECT [::1]:443 HTTP/1.1\r\nHost: [::1]:443\r\n\r\n",
		"GET http://169.254.169.254/latest/meta-data/ HTTP/1.1\r\nHost: 169.254.169.254\r\n\r\n",
		"CONNECT example.com:22 HTTP/1.1\r\nHost: example.com:22\r\n\r\n",
	} {
		conn, err := net.Dial("tcp", fmt.Sprintf("127.0.0.1:%d", p.port()))
		if err != nil {
			t.Fatal(err)
		}
		fmt.Fprint(conn, request)
		line, _ := bufio.NewReader(conn).ReadString('\n')
		conn.Close()
		if strings.TrimSpace(line) != "HTTP/1.1 403 Forbidden" {
			t.Errorf("%q: got %q", strings.SplitN(request, "\r\n", 2)[0], line)
		}
	}

	for _, host := range []string{"127.0.0.1", "localhost", "::1", "169.254.169.254", "example.com"} {
		if !p.wasBlocked(host) {
			t.Errorf("%s not recorded as blocked", host)
		}
	}
}
