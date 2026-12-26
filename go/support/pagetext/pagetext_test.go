package pagetext

import (
	"strings"
	"testing"
	"unicode/utf8"
)

func extract(t *testing.T, html string) string {
	t.Helper()
	text, err := Extract(strings.NewReader(html))
	if err != nil {
		t.Fatal(err)
	}

	return text
}

func TestScriptsStylesAndPageChromeAreDropped(t *testing.T) {
	html := `<html><head><title>T</title><style>p{}</style></head><body>` +
		`<header>Site menu</header><nav>Home About</nav>` +
		`<p>First   paragraph.</p><script>alert(1)</script><p>Second</p>` +
		`<footer>Copyright</footer></body></html>`

	if got := extract(t, html); got != "First paragraph. Second" {
		t.Fatalf("got %q", got)
	}
}

func TestMainIsPreferredOverTheRestOfTheBody(t *testing.T) {
	html := `<body><aside>Related links</aside><main><h1>Post</h1><p>Body text.</p></main></body>`

	if got := extract(t, html); got != "Post Body text." {
		t.Fatalf("got %q", got)
	}
}

func TestLongPagesAreCut(t *testing.T) {
	got := extract(t, "<p>"+strings.Repeat("가", MaxChars+100)+"</p>")

	if n := utf8.RuneCountInString(got); n != MaxChars {
		t.Fatalf("got %d characters", n)
	}
}
