//! Gets user-supplied URLs without letting them reach internal addresses (SSRF).

use std::net::{IpAddr, SocketAddr};
use std::sync::{Arc, LazyLock};
use std::time::Duration;

use ipnet::IpNet;
use laravel::http::client::reqwest::dns::{Addrs, Name, Resolve, Resolving};
use laravel::http::client::reqwest::{self, Url};
use laravel::http::client::{self, Client};
use laravel::stream::TryStreamExt;

#[derive(Debug, thiserror::Error)]
pub enum FetchError {
    /// The URL, or an address it resolved to, may not be fetched...
    #[error("blocked: {0}")]
    Blocked(String),
    /// The page could not be fetched (timeout, error status, too many redirects)...
    #[error("fetch failed: {0}")]
    Failed(String),
}

/// The same ranges as the PHP and Go versions...
static BLOCKED: LazyLock<Vec<IpNet>> = LazyLock::new(|| {
    [
        "0.0.0.0/8", "10.0.0.0/8", "100.64.0.0/10", "127.0.0.0/8", "169.254.0.0/16", "172.16.0.0/12",
        "192.0.0.0/24", "192.0.2.0/24", "192.88.99.0/24", "192.168.0.0/16", "198.18.0.0/15",
        "198.51.100.0/24", "203.0.113.0/24", "224.0.0.0/4", "240.0.0.0/4",
        "::/96", "::ffff:0:0/96", "64:ff9b::/96", "64:ff9b:1::/48", "100::/64", "2001::/23",
        "2001:db8::/32", "2002::/16", "3fff::/20", "fc00::/7", "fe80::/10", "fec0::/10", "ff00::/8",
    ]
    .iter()
    .map(|cidr| cidr.parse().expect("valid CIDR"))
    .collect()
});

#[derive(Clone, Debug)]
pub struct Policy {
    pub ports: Vec<u16>,
    /// Addresses allowed even inside the blocked ranges. Empty in production; tests use it...
    pub trusted: Vec<IpAddr>,
    pub timeout: Duration,
    pub max_bytes: usize,
    pub max_redirects: usize,
    pub user_agent: String,
}

impl Default for Policy {
    fn default() -> Self {
        Self {
            ports: vec![80, 443, 8080, 8443],
            trusted: Vec::new(),
            timeout: Duration::from_secs(5),
            max_bytes: 2 << 20,
            max_redirects: 3,
            user_agent: "Mozilla/5.0 (compatible; MarklyBot/1.0; +bookmark metadata fetcher)".into(),
        }
    }
}

impl Policy {
    pub fn blocked_ip(&self, ip: IpAddr) -> bool {
        let unmapped = match ip {
            IpAddr::V6(v6) => v6.to_ipv4_mapped().map_or(ip, IpAddr::V4),
            v4 => v4,
        };
        if self.trusted.contains(&ip) || self.trusted.contains(&unmapped) {
            return false;
        }

        BLOCKED.iter().any(|net| net.contains(&ip) || net.contains(&unmapped))
    }

    /// Checks scheme, credentials, port and IP literals. Host names are checked again by the resolver,
    /// against the addresses they actually resolve to. The URL parser already turns spellings like
    /// `2130706433` or `0x7f.1` into an IPv4 address, so they are caught here as literals...
    pub fn check_url(&self, raw: &str) -> Result<Url, FetchError> {
        let url = Url::parse(raw).map_err(|_| FetchError::Blocked("not a URL".into()))?;
        if !matches!(url.scheme(), "http" | "https") {
            return Err(FetchError::Blocked("only http(s) URLs".into()));
        }
        if !url.username().is_empty() || url.password().is_some() {
            return Err(FetchError::Blocked("credentials in the URL".into()));
        }
        let port = url.port_or_known_default().unwrap_or(0);
        if !self.ports.contains(&port) {
            return Err(FetchError::Blocked(format!("port {port}")));
        }

        match url.host() {
            Some(url::Host::Ipv4(ip)) if self.blocked_ip(IpAddr::V4(ip)) => {
                Err(FetchError::Blocked(format!("address {ip}")))
            }
            Some(url::Host::Ipv6(ip)) if self.blocked_ip(IpAddr::V6(ip)) => {
                Err(FetchError::Blocked(format!("address {ip}")))
            }
            Some(url::Host::Domain(host)) if host == "localhost" || host.ends_with(".localhost") => {
                Err(FetchError::Blocked(format!("host {host}")))
            }
            None => Err(FetchError::Blocked("no host".into())),
            _ => Ok(url),
        }
    }
}

/// Resolves a host name and refuses it when any address is blocked. reqwest then connects only to the
/// addresses returned here, so the check and the connection use the same IPs (no DNS rebinding gap).
/// reqwest skips the resolver for IP literals: `check_url` covers those...
struct CheckedResolver(Arc<Policy>);

impl Resolve for CheckedResolver {
    fn resolve(&self, name: Name) -> Resolving {
        let policy = self.0.clone();

        Box::pin(async move {
            let host = name.as_str().to_owned();
            let addrs: Vec<SocketAddr> = tokio::net::lookup_host((host.as_str(), 0)).await?.collect();
            if addrs.is_empty() || addrs.iter().any(|addr| policy.blocked_ip(addr.ip())) {
                return Err(Box::new(FetchError::Blocked(format!("{host} resolves to {addrs:?}"))) as _);
            }

            Ok(Box::new(addrs.into_iter()) as Addrs)
        })
    }
}

pub struct Page {
    /// Where the page was found, after redirects...
    pub url: Url,
    pub content_type: String,
    /// At most `Policy::max_bytes` bytes...
    pub body: Vec<u8>,
}

/// Sends through a dedicated Laravel HTTP client, so `client::fake()` intercepts it in tests and real
/// sockets go through the resolver. Redirects are followed by hand so every hop is checked; proxies from
/// the environment are off; the body is streamed and cut at `max_bytes`...
pub struct Fetcher {
    pub policy: Arc<Policy>,
    client: Client,
}

impl Fetcher {
    pub fn new(policy: Policy) -> Self {
        let policy = Arc::new(policy);
        let resolver = Arc::new(CheckedResolver(policy.clone()));
        let client = Client::new()
            .timeout(policy.timeout)
            .connect_timeout(policy.timeout)
            .user_agent(&policy.user_agent)
            .configure_transport(move |transport| {
                transport
                    .dns_resolver(resolver.clone())
                    .redirect(reqwest::redirect::Policy::none())
                    .no_proxy()
            });

        Self { policy, client }
    }

    pub async fn get(&self, raw: &str, accept: &str) -> Result<Page, FetchError> {
        // The per-request timeout applies per chunk while streaming; this one bounds the whole fetch...
        let total = self.policy.timeout * 2;
        tokio::time::timeout(total, self.follow(raw, accept))
            .await
            .unwrap_or_else(|_| Err(FetchError::Failed("timed out".into())))
    }

    async fn follow(&self, raw: &str, accept: &str) -> Result<Page, FetchError> {
        let mut url = self.policy.check_url(raw)?;

        for hop in 0.. {
            let response = self
                .client
                .get(url.as_str())
                .header("accept", accept)
                .stream()
                .await
                .map_err(blocked_or_failed)?;

            let status = response.status();
            if status.is_redirection()
                && let Some(location) = response.header("location")
            {
                if hop >= self.policy.max_redirects {
                    return Err(FetchError::Failed("too many redirects".into()));
                }
                let next = url.join(location).map_err(|_| FetchError::Failed("bad redirect".into()))?;
                url = self.policy.check_url(next.as_str())?;

                continue;
            }
            if !status.is_success() {
                return Err(FetchError::Failed(format!("upstream responded with {status}")));
            }

            let content_type = response.header("content-type").unwrap_or("").to_ascii_lowercase();
            let mut body = Vec::new();
            let mut chunks = response.chunks();
            while let Some(chunk) = chunks.try_next().await.map_err(blocked_or_failed)? {
                let room = self.policy.max_bytes - body.len();
                body.extend_from_slice(&chunk[..chunk.len().min(room)]);
                if body.len() >= self.policy.max_bytes {
                    break; // the rest is never read
                }
            }

            return Ok(Page { url, content_type, body });
        }

        unreachable!()
    }
}

/// The resolver's refusal comes back wrapped in reqwest's and the client's errors...
fn blocked_or_failed(error: client::Error) -> FetchError {
    let mut source: Option<&(dyn std::error::Error + 'static)> = Some(&error);
    while let Some(err) = source {
        if let Some(FetchError::Blocked(reason)) = err.downcast_ref::<FetchError>() {
            return FetchError::Blocked(reason.clone());
        }
        source = err.source();
    }

    FetchError::Failed(error.to_string())
}
