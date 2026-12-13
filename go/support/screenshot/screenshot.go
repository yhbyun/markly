// Package screenshot takes a 640x400 JPEG of a page (a 1280x800 window at half scale) with headless
// Chromium, whose only network path is an egress proxy that checks every address...
package screenshot

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"strconv"
	"time"

	"go.laravel.com/process"

	"app/support/fetch"
)

var ErrFailed = errors.New("screenshot failed")

var defaultChromium = []string{"/usr/bin/chromium", "/usr/bin/chromium-browser", "/usr/bin/google-chrome"}

// Background services Chromium would otherwise call home with...
const disabledFeatures = "DnsOverHttps,HttpsUpgrades,HttpsFirstBalancedModeAutoEnable,MediaRouter," +
	"OptimizationHints,NetworkTimeServiceQuerying,PreconnectToSearch,LensOverlay,AutofillServerCommunication,Translate"

type Taker struct {
	Policy fetch.Policy
	// Empty: the first of /usr/bin/chromium, /usr/bin/chromium-browser, /usr/bin/google-chrome...
	ChromiumPath string
	// Only when the worker runs as root, which needs Chromium's --no-sandbox...
	AllowNoSandbox bool
	Timeout        time.Duration
	MaxBytes       int64
	MaxSockets     int
}

func (t *Taker) Capture(ctx context.Context, url string) ([]byte, error) {
	target, err := t.Policy.CheckURL(url)
	if err != nil {
		return nil, fmt.Errorf("%w: %w", ErrFailed, err)
	}

	chromium, err := t.chromium()
	if err != nil {
		return nil, err
	}
	asRoot := os.Geteuid() == 0
	if asRoot && !t.AllowNoSandbox {
		return nil, fmt.Errorf("%w: refusing to run Chromium as root without its sandbox; run the worker as another user, or set SCREENSHOT_ALLOW_NO_SANDBOX=1 to accept the risk", ErrFailed)
	}

	dir, err := os.MkdirTemp("", "markly-screenshot-")
	if err != nil {
		return nil, err
	}
	defer os.RemoveAll(dir)

	proxy, err := startProxy(t.Policy, t.MaxBytes, t.MaxSockets)
	if err != nil {
		return nil, err
	}
	defer proxy.close()

	// Chromium writes settings under XDG_CONFIG_HOME and crashes when it can't...
	_, runErr := process.Timeout(t.Timeout).
		Env("XDG_CONFIG_HOME", dir).
		Env("XDG_CACHE_HOME", dir).
		EnsureSuccessful().
		Run(ctx, chromium, append(flags(dir, proxy.port(), asRoot), target.String())...)

	switch {
	case proxy.wasBlocked(target.Hostname()):
		return nil, fmt.Errorf("%w: the page itself is blocked by the egress policy", ErrFailed)
	case proxy.exceeded.Load():
		return nil, fmt.Errorf("%w: the page exceeded the download budget", ErrFailed)
	case runErr != nil:
		return nil, fmt.Errorf("%w: %w", ErrFailed, runErr)
	}

	jpeg, err := os.ReadFile(filepath.Join(dir, "shot.jpeg"))
	if err != nil || !bytes.HasPrefix(jpeg, []byte{0xFF, 0xD8, 0xFF}) {
		return nil, fmt.Errorf("%w: Chromium wrote no screenshot", ErrFailed)
	}

	return jpeg, nil
}

func (t *Taker) chromium() (string, error) {
	candidates := defaultChromium
	if t.ChromiumPath != "" {
		candidates = []string{t.ChromiumPath}
	}
	for _, path := range candidates {
		if info, err := os.Stat(path); err == nil && info.Mode()&0o111 != 0 {
			return path, nil
		}
	}

	return "", fmt.Errorf("%w: Chromium not found, set CHROMIUM_PATH", ErrFailed)
}

func flags(dir string, proxyPort int, asRoot bool) []string {
	args := []string{
		"--headless",
		"--user-data-dir=" + filepath.Join(dir, "profile"),
		// The .jpeg extension makes Chromium write a JPEG: no image library needed...
		"--screenshot=" + filepath.Join(dir, "shot.jpeg"),
		"--window-size=1280,800",
		"--force-device-scale-factor=0.5",
		"--hide-scrollbars",
		"--proxy-server=http://127.0.0.1:" + strconv.Itoa(proxyPort),
		// Chromium skips the proxy for loopback unless told not to...
		"--proxy-bypass-list=<-loopback>",
		// QUIC and WebRTC would go around an HTTP proxy...
		"--disable-quic",
		"--force-webrtc-ip-handling-policy=disable_non_proxied_udp",
		"--webrtc-ip-handling-policy=disable_non_proxied_udp",
		"--disable-features=" + disabledFeatures,
		"--disable-background-networking",
		"--disable-sync",
		"--disable-extensions",
		"--disable-gpu",
		"--disable-dev-shm-usage",
		"--no-first-run",
		"--no-default-browser-check",
		"--no-pings",
		"--mute-audio",
		"--autoplay-policy=user-gesture-required",
		"--lang=ko-KR",
		"--js-flags=--max-old-space-size=256",
	}
	if asRoot {
		args = append(args, "--no-sandbox")
	}

	return args
}
