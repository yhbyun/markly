// Package pagetext reads the readable text of a page, for the summarizer.
package pagetext

import (
	"bytes"
	"context"
	"io"
	"slices"
	"strings"

	"golang.org/x/net/html"
	"golang.org/x/net/html/charset"

	"app/support/fetch"
)

// MaxChars is how many characters go to the model at most; longer pages are cut.
const MaxChars = 12000

var (
	skipped = []string{"script", "style", "noscript", "template", "svg", "iframe", "nav", "header", "footer", "form"}
	blocks  = []string{"p", "div", "li", "br", "h1", "h2", "h3", "h4", "h5", "h6", "td", "th", "tr", "pre", "blockquote", "section", "article", "dt", "dd"}
)

// Read returns "" when the page is not HTML or has no text.
func Read(ctx context.Context, fetcher *fetch.Fetcher, raw string) (string, error) {
	page, err := fetcher.Get(ctx, raw, "text/html,application/xhtml+xml;q=0.9")
	if err != nil {
		return "", err
	}

	if !strings.HasPrefix(page.ContentType, "text/html") && !strings.HasPrefix(page.ContentType, "application/xhtml+xml") {
		return "", nil
	}

	body, err := charset.NewReader(bytes.NewReader(page.Body), page.ContentType)
	if err != nil {
		body = bytes.NewReader(page.Body)
	}

	return Extract(body)
}

func Extract(r io.Reader) (string, error) {
	doc, err := html.Parse(r)
	if err != nil {
		return "", err
	}

	// Most articles sit in <main> or <article>; fall back to the whole body.
	root := find(doc, "main")
	if root == nil {
		root = find(doc, "article")
	}
	if root == nil {
		root = find(doc, "body")
	}
	if root == nil {
		return "", nil
	}

	var raw strings.Builder
	collect(root, &raw)

	text := strings.Join(strings.Fields(raw.String()), " ")
	if runes := []rune(text); len(runes) > MaxChars {
		text = string(runes[:MaxChars])
	}

	return text, nil
}

func find(node *html.Node, tag string) *html.Node {
	for n := range node.Descendants() {
		if n.Type == html.ElementNode && n.Data == tag {
			return n
		}
	}

	return nil
}

// collect writes text nodes in order, skipping page chrome. A space after each block element
// keeps "end.</p><p>Next" from becoming "end.Next".
func collect(node *html.Node, out *strings.Builder) {
	for child := range node.ChildNodes() {
		switch {
		case child.Type == html.TextNode:
			out.WriteString(child.Data)
		case child.Type == html.ElementNode && slices.Contains(skipped, child.Data):
		case child.Type == html.ElementNode:
			collect(child, out)
			if slices.Contains(blocks, child.Data) {
				out.WriteByte(' ')
			}
		}
	}
}
