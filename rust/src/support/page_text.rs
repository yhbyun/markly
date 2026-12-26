//! The readable text of a page, for the summarizer.

use scraper::{ElementRef, Html, Node, Selector};

use crate::support::fetch::{FetchError, Fetcher};
use crate::support::page_meta::decode;

/// Characters sent to the model at most; longer pages are cut.
pub const MAX_CHARS: usize = 12_000;

const SKIPPED: &[&str] = &["script", "style", "noscript", "template", "svg", "iframe", "nav", "header", "footer", "form"];
const BLOCKS: &[&str] = &[
    "p", "div", "li", "br", "h1", "h2", "h3", "h4", "h5", "h6", "td", "th", "tr", "pre", "blockquote", "section",
    "article", "dt", "dd",
];

/// Empty when the page is not HTML or has no text.
pub async fn read(fetcher: &Fetcher, url: &str) -> Result<String, FetchError> {
    let page = fetcher.get(url, "text/html,application/xhtml+xml;q=0.9").await?;

    if !page.content_type.starts_with("text/html") && !page.content_type.starts_with("application/xhtml+xml") {
        return Ok(String::new());
    }

    Ok(extract(&decode(&page.body, &page.content_type)))
}

pub fn extract(html: &str) -> String {
    let document = Html::parse_document(html);
    let first = |css: &str| document.select(&Selector::parse(css).expect("valid selector")).next();

    // Most articles sit in <main> or <article>; fall back to the whole body.
    let Some(root) = first("main").or_else(|| first("article")).or_else(|| first("body")) else {
        return String::new();
    };

    let mut raw = String::new();
    collect(root, &mut raw);

    let text = raw.split_whitespace().collect::<Vec<_>>().join(" ");
    match text.char_indices().nth(MAX_CHARS) {
        Some((cut, _)) => text[..cut].to_owned(),
        None => text,
    }
}

/// Text nodes in order, skipping page chrome. A space after each block element keeps
/// "end.</p><p>Next" from becoming "end.Next".
fn collect(element: ElementRef, out: &mut String) {
    for child in element.children() {
        match child.value() {
            Node::Text(text) => out.push_str(text),
            Node::Element(el) if SKIPPED.contains(&el.name()) => {}
            Node::Element(el) => {
                if let Some(child) = ElementRef::wrap(child) {
                    collect(child, out);
                }
                if BLOCKS.contains(&el.name()) {
                    out.push(' ');
                }
            }
            _ => {}
        }
    }
}
