package pagemeta

import (
	"net/url"
	"strings"
	"testing"
	"unicode/utf8"
)

func parse(t *testing.T, html, page string) Meta {
	t.Helper()
	u, _ := url.Parse(page)
	meta, err := Parse(strings.NewReader(html), u)
	if err != nil {
		t.Fatal(err)
	}

	return meta
}

func TestOpenGraphWinsAndURLsResolveAgainstBase(t *testing.T) {
	meta := parse(t, `<html><head>
		<base href="https://cdn.example.com/assets/">
		<title>Plain title</title>
		<meta property="og:title" content="  OG   title ">
		<meta name="description" content="Plain description">
		<meta property="og:image" content="img/cover.png">
		<link rel="Shortcut Icon" href="/x.ico">
		<link rel="icon" href="favicon.svg">
	</head></html>`, "https://example.com/post/1")

	if *meta.Title != "OG title" || *meta.Description != "Plain description" ||
		*meta.ThumbnailURL != "https://cdn.example.com/assets/img/cover.png" ||
		*meta.FaviconURL != "https://cdn.example.com/assets/favicon.svg" {
		t.Fatalf("meta = %+v", meta)
	}
}

func TestFallsBackToTheTitleTagAndDefaultFaviconAndDropsScriptURLs(t *testing.T) {
	meta := parse(t, `<title>Only title</title><meta property="og:image" content="javascript:alert(1)">`, "https://example.com/a/b")

	if *meta.Title != "Only title" || meta.ThumbnailURL != nil || *meta.FaviconURL != "https://example.com/favicon.ico" {
		t.Fatalf("meta = %+v", meta)
	}
}

func TestLongTextIsCutWithAnEllipsis(t *testing.T) {
	meta := parse(t, "<title>"+strings.Repeat("가", 400)+"</title>", "https://example.com")

	if utf8.RuneCountInString(*meta.Title) != 300 || !strings.HasSuffix(*meta.Title, "…") {
		t.Fatalf("title has %d runes", utf8.RuneCountInString(*meta.Title))
	}
}
