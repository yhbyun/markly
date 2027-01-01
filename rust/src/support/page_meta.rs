//! Reads what a page says about itself: title, description, preview image, favicon.

use laravel::cache;
use laravel::http::client::reqwest::Url;
use laravel::prelude::*;
use scraper::{Html, Selector};
use serde::{Deserialize, Serialize};
use sha2::{Digest, Sha256};

use crate::support::fetch::{FetchError, Fetcher};

/// Matches PageMeta in resources/js/api.ts...
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct PageMeta {
    pub url: String,
    pub title: Option<String>,
    pub description: Option<String>,
    pub thumbnail_url: Option<String>,
    pub favicon_url: Option<String>,
}

/// Cached: the same URL is read when it's pasted into the form and again when the bookmark is
/// saved, and often by more than one user. Served as it is for an hour; for a day after that, a
/// request gets it right away and a refresh runs in the background. A page that can't be read
/// returns the error and nothing is stored, so the next paste tries again.
pub async fn read(fetcher: &Inject<Fetcher>, raw: &str) -> Result<PageMeta, FetchError> {
    // A hash, not the URL: URLs go up to 2048 characters.
    let hash: String = Sha256::digest(raw.as_bytes()).iter().map(|b| format!("{b:02x}")).collect();
    let key = format!("page-meta:{hash}");
    // The refresh may run after the response, so the closure owns what it uses: a clone of the
    // Arc behind Inject and of the URL.
    let (fetcher, url) = (fetcher.clone(), raw.to_owned());

    cache::flexible(&key, 1.hours(), 24.hours(), async move || Ok(fetch(&fetcher, &url).await?))
        .await
        .map_err(|error| match error.downcast_ref::<FetchError>() {
            Some(FetchError::Blocked(reason)) => FetchError::Blocked(reason.clone()),
            Some(FetchError::Failed(reason)) => FetchError::Failed(reason.clone()),
            // The cache itself failed: treat it as a page that couldn't be read.
            None => FetchError::Failed(error.to_string()),
        })
}

async fn fetch(fetcher: &Fetcher, raw: &str) -> Result<PageMeta, FetchError> {
    let page = fetcher.get(raw, "text/html,application/xhtml+xml;q=0.9,*/*;q=0.5").await?;

    if !page.content_type.starts_with("text/html") && !page.content_type.starts_with("application/xhtml+xml") {
        return Ok(PageMeta {
            url: page.url.to_string(),
            thumbnail_url: page.content_type.starts_with("image/").then(|| page.url.to_string()),
            favicon_url: resolve(Some("/favicon.ico"), &page.url),
            ..PageMeta::default()
        });
    }

    Ok(parse(&decode(&page.body, &page.content_type), &page.url))
}

/// Header charset first, then `<meta charset>`, else UTF-8 (EUC-KR pages too)...
pub(crate) fn decode(bytes: &[u8], content_type: &str) -> String {
    let head = String::from_utf8_lossy(&bytes[..bytes.len().min(4096)]).to_ascii_lowercase();
    let label = charset_after(content_type, "charset=").or_else(|| {
        head.match_indices("<meta")
            .find_map(|(at, _)| charset_after(&head[at..head[at..].find('>').map_or(head.len(), |end| at + end)], "charset="))
    });
    let encoding = label
        .and_then(|label| encoding_rs::Encoding::for_label(label.as_bytes()))
        .unwrap_or(encoding_rs::UTF_8);

    encoding.decode(bytes).0.into_owned()
}

fn charset_after(text: &str, key: &str) -> Option<String> {
    let lowered = text.to_ascii_lowercase();
    let start = lowered.find(key)? + key.len();
    let value: String = lowered[start..]
        .trim_start_matches(['"', '\''])
        .chars()
        .take_while(|c| c.is_ascii_alphanumeric() || *c == '-' || *c == '_')
        .collect();

    (!value.is_empty()).then_some(value)
}

/// Relative URLs resolve against the page URL, or its `<base href>`...
pub fn parse(html: &str, page_url: &Url) -> PageMeta {
    let document = Html::parse_document(html);
    let select = |css: &str| Selector::parse(css).expect("valid selector");

    let base = document
        .select(&select("base[href]"))
        .next()
        .and_then(|el| resolve(el.value().attr("href"), page_url))
        .and_then(|href| Url::parse(&href).ok())
        .unwrap_or_else(|| page_url.clone());

    let meta = |keys: &[&str]| -> Option<String> {
        keys.iter().find_map(|key| {
            document
                .select(&select(&format!(r#"meta[property="{key}"], meta[name="{key}"]"#)))
                .filter_map(|el| el.value().attr("content"))
                .find(|content| !content.trim().is_empty())
                .map(str::to_owned)
        })
    };

    let title_tag = document.select(&select("title")).next().map(|el| el.text().collect::<String>());
    let title = clean(meta(&["og:title", "twitter:title"]).or(title_tag).as_deref(), 300);
    let description = clean(meta(&["og:description", "twitter:description", "description"]).as_deref(), 500);
    let thumbnail_url = resolve(
        meta(&["og:image", "og:image:url", "og:image:secure_url", "twitter:image", "twitter:image:src"]).as_deref(),
        &base,
    );

    let links = select("link[rel][href]");
    let favicon_url = ["icon", "shortcut icon", "apple-touch-icon"]
        .iter()
        .find_map(|rel| {
            document
                .select(&links)
                .find(|el| {
                    let value = el.value().attr("rel").unwrap_or("").to_lowercase();
                    value.split_whitespace().collect::<Vec<_>>().join(" ") == *rel
                })
                .and_then(|el| resolve(el.value().attr("href"), &base))
        })
        .or_else(|| resolve(Some("/favicon.ico"), page_url));

    PageMeta { url: page_url.to_string(), title, description, thumbnail_url, favicon_url }
}

fn clean(value: Option<&str>, max: usize) -> Option<String> {
    let text = value?.split_whitespace().collect::<Vec<_>>().join(" ");
    if text.is_empty() {
        return None;
    }
    if text.chars().count() > max {
        return Some(format!("{}…", text.chars().take(max - 1).collect::<String>()));
    }

    Some(text)
}

/// An absolute http(s) URL, or None for javascript:, data: and the like...
fn resolve(href: Option<&str>, base: &Url) -> Option<String> {
    let url = base.join(href?.trim()).ok()?;

    matches!(url.scheme(), "http" | "https").then(|| url.to_string())
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn open_graph_wins_and_relative_urls_resolve() {
        let base = Url::parse("https://example.com/a/b").unwrap();
        let meta = parse(
            r#"<title> Plain  title </title>
               <meta property="og:title" content="OG Title">
               <meta name="description" content="  A   description ">
               <meta property="og:image" content="/img.png">
               <link rel="Shortcut Icon" href="fav.ico">"#,
            &base,
        );

        assert_eq!(meta.title.as_deref(), Some("OG Title"));
        assert_eq!(meta.description.as_deref(), Some("A description"));
        assert_eq!(meta.thumbnail_url.as_deref(), Some("https://example.com/img.png"));
        assert_eq!(meta.favicon_url.as_deref(), Some("https://example.com/a/fav.ico"));
    }

    #[test]
    fn script_urls_are_dropped_for_the_default_favicon() {
        let base = Url::parse("https://example.com/x").unwrap();
        let meta = parse("<title>Hello\n world</title><link rel=icon href='javascript:alert(1)'>", &base);

        assert_eq!(meta.title.as_deref(), Some("Hello world"));
        assert_eq!(meta.favicon_url.as_deref(), Some("https://example.com/favicon.ico"));
    }

    #[test]
    fn the_charset_comes_from_the_header_or_the_meta_tag() {
        let (euc_kr, _, _) = encoding_rs::EUC_KR.encode("<title>한글</title>");

        assert!(decode(&euc_kr, "text/html; charset=EUC-KR").contains("한글"));
        let tagged = [b"<meta charset=\"euc-kr\">".as_slice(), &euc_kr].concat();
        assert!(decode(&tagged, "text/html").contains("한글"));
    }

    #[test]
    fn long_text_is_cut_with_an_ellipsis() {
        assert_eq!(clean(Some(&"가".repeat(10)), 5).as_deref(), Some("가가가가…"));
    }
}
