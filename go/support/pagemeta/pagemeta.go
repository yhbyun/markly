// Package pagemeta reads what a page says about itself: title, description, preview image, favicon...
package pagemeta

import (
	"bytes"
	"context"
	"io"
	"net/url"
	"strings"
	"unicode/utf8"

	"golang.org/x/net/html"
	"golang.org/x/net/html/charset"

	"app/support/fetch"
)

// Meta matches PageMeta in resources/js/api.ts...
type Meta struct {
	URL          string  `json:"url"`
	Title        *string `json:"title"`
	Description  *string `json:"description"`
	ThumbnailURL *string `json:"thumbnailUrl"`
	FaviconURL   *string `json:"faviconUrl"`
}

func Read(ctx context.Context, fetcher *fetch.Fetcher, raw string) (Meta, error) {
	page, err := fetcher.Get(ctx, raw, "text/html,application/xhtml+xml;q=0.9,*/*;q=0.5")
	if err != nil {
		return Meta{}, err
	}

	if !strings.HasPrefix(page.ContentType, "text/html") && !strings.HasPrefix(page.ContentType, "application/xhtml+xml") {
		meta := Meta{URL: page.URL.String(), FaviconURL: resolve("/favicon.ico", page.URL)}
		if strings.HasPrefix(page.ContentType, "image/") {
			meta.ThumbnailURL = new(page.URL.String())
		}

		return meta, nil
	}

	// Header charset first, then <meta charset>, else UTF-8 (EUC-KR pages too)...
	utf8Body, err := charset.NewReader(bytes.NewReader(page.Body), page.ContentType)
	if err != nil {
		utf8Body = bytes.NewReader(page.Body)
	}

	return Parse(utf8Body, page.URL)
}

func Parse(r io.Reader, pageURL *url.URL) (Meta, error) {
	doc, err := html.Parse(r)
	if err != nil {
		return Meta{}, err
	}

	var title string
	var baseHref *string
	metas := map[string]string{}
	var icons []struct{ rel, href string }

	for node := range doc.Descendants() {
		if node.Type != html.ElementNode {
			continue
		}
		switch node.Data {
		case "title":
			if title == "" && node.FirstChild != nil {
				title = node.FirstChild.Data
			}
		case "base":
			if href, ok := attr(node, "href"); ok && baseHref == nil {
				baseHref = &href
			}
		case "meta":
			key, ok := attr(node, "property")
			if !ok {
				key, _ = attr(node, "name")
			}
			content, _ := attr(node, "content")
			if _, seen := metas[key]; key != "" && !seen && strings.TrimSpace(content) != "" {
				metas[key] = content
			}
		case "link":
			rel, _ := attr(node, "rel")
			href, ok := attr(node, "href")
			if ok {
				icons = append(icons, struct{ rel, href string }{strings.Join(strings.Fields(strings.ToLower(rel)), " "), href})
			}
		}
	}

	base := pageURL
	if baseHref != nil {
		if parsed, err := pageURL.Parse(strings.TrimSpace(*baseHref)); err == nil {
			base = parsed
		}
	}
	first := func(keys ...string) string {
		for _, key := range keys {
			if value, ok := metas[key]; ok {
				return value
			}
		}

		return ""
	}

	meta := Meta{
		URL:          pageURL.String(),
		Title:        clean(cmpOr(first("og:title", "twitter:title"), title), 300),
		Description:  clean(first("og:description", "twitter:description", "description"), 500),
		ThumbnailURL: resolve(first("og:image", "og:image:url", "og:image:secure_url", "twitter:image", "twitter:image:src"), base),
	}
	for _, rel := range []string{"icon", "shortcut icon", "apple-touch-icon"} {
		for _, icon := range icons {
			if icon.rel == rel && meta.FaviconURL == nil {
				meta.FaviconURL = resolve(icon.href, base)
			}
		}
	}
	if meta.FaviconURL == nil {
		meta.FaviconURL = resolve("/favicon.ico", pageURL)
	}

	return meta, nil
}

func attr(node *html.Node, name string) (string, bool) {
	for _, a := range node.Attr {
		if a.Key == name {
			return a.Val, true
		}
	}

	return "", false
}

func cmpOr(values ...string) string {
	for _, value := range values {
		if strings.TrimSpace(value) != "" {
			return value
		}
	}

	return ""
}

func clean(text string, max int) *string {
	text = strings.Join(strings.Fields(text), " ")
	if text == "" {
		return nil
	}
	if utf8.RuneCountInString(text) > max {
		text = string([]rune(text)[:max-1]) + "…"
	}

	return &text
}

// resolve returns an absolute http(s) URL, or nil for javascript:, data: and the like...
func resolve(href string, base *url.URL) *string {
	if strings.TrimSpace(href) == "" {
		return nil
	}
	u, err := base.Parse(strings.TrimSpace(href))
	if err != nil || (u.Scheme != "http" && u.Scheme != "https") {
		return nil
	}

	return new(u.String())
}
