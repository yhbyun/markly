use std::collections::HashSet;
use std::net::SocketAddr;
use std::sync::atomic::{AtomicBool, AtomicU64, Ordering};
use std::sync::{Arc, Mutex};
use std::time::Duration;

use tokio::io::{AsyncBufReadExt, AsyncRead, AsyncReadExt, AsyncWrite, AsyncWriteExt, BufReader};
use tokio::net::{TcpListener, TcpStream};
use tokio::sync::Semaphore;
use tokio::task::JoinHandle;
use url::Url;

use crate::support::fetch::Policy;

pub const EGRESS_HEADER: &str = "x-markly-egress";

const CONNECT_TIMEOUT: Duration = Duration::from_secs(10);
const IDLE_TIMEOUT: Duration = Duration::from_secs(30);
const MAX_HEAD_BYTES: usize = 64 * 1024;

const HOP_BY_HOP: [&str; 9] = [
    "connection",
    "proxy-connection",
    "proxy-authorization",
    "proxy-authenticate",
    "keep-alive",
    "te",
    "trailer",
    "transfer-encoding",
    "upgrade",
];

/// A forward proxy for one screenshot, inside the worker's own process (a tokio task per connection,
/// as in Go; PHP needs a child process): the only network path its browser has.
///
/// It listens on 127.0.0.1 only, accepts CONNECT tunnels and absolute-URI HTTP requests, resolves
/// each target once, refuses it unless the port is allowed and every resolved address is public,
/// and connects to exactly the validated address (no DNS rebinding window). All traffic counts
/// against a byte budget; exceeding it cuts every connection.
pub struct EgressProxy {
    pub port: u16,
    session: Arc<Session>,
    accept: JoinHandle<()>,
}

struct Session {
    policy: Policy,
    bytes: AtomicU64,
    max_bytes: u64,
    exceeded: AtomicBool,
    sockets: Semaphore,
    blocked_hosts: Mutex<HashSet<String>>,
    closed: AtomicBool,
}

impl EgressProxy {
    pub async fn start(policy: Policy, max_bytes: u64, max_sockets: usize) -> std::io::Result<Self> {
        let listener = TcpListener::bind(("127.0.0.1", 0)).await?;
        let port = listener.local_addr()?.port();
        let session = Arc::new(Session {
            policy,
            bytes: AtomicU64::new(0),
            max_bytes,
            exceeded: AtomicBool::new(false),
            sockets: Semaphore::new(max_sockets),
            blocked_hosts: Mutex::new(HashSet::new()),
            closed: AtomicBool::new(false),
        });

        let accept_session = session.clone();
        let accept = tokio::spawn(async move {
            let mut connections = tokio::task::JoinSet::new();
            while let Ok((stream, peer)) = listener.accept().await {
                if !peer.ip().is_loopback() {
                    continue;
                }
                let session = accept_session.clone();
                connections.spawn(async move {
                    let _ = handle(stream, session).await;
                });
            }
        });

        Ok(Self { port, session, accept })
    }

    pub fn exceeded(&self) -> bool {
        self.session.exceeded.load(Ordering::SeqCst)
    }

    pub fn was_blocked(&self, host: &str) -> bool {
        let host = host.trim_start_matches('[').trim_end_matches(']').to_ascii_lowercase();
        self.session
            .blocked_hosts
            .lock()
            .map(|hosts| hosts.contains(&host))
            .unwrap_or(false)
    }
}

impl Drop for EgressProxy {
    fn drop(&mut self) {
        self.session.closed.store(true, Ordering::SeqCst);
        self.accept.abort();
    }
}

impl Session {
    fn count(&self, bytes: usize) -> bool {
        let total = self.bytes.fetch_add(bytes as u64, Ordering::SeqCst) + bytes as u64;
        if total > self.max_bytes {
            self.exceeded.store(true, Ordering::SeqCst);
        }
        !self.exceeded.load(Ordering::SeqCst) && !self.closed.load(Ordering::SeqCst)
    }

    fn block(&self, host: &str) {
        if let Ok(mut hosts) = self.blocked_hosts.lock() {
            hosts.insert(host.trim_start_matches('[').trim_end_matches(']').to_ascii_lowercase());
        }
    }
}

async fn handle(stream: TcpStream, session: Arc<Session>) -> std::io::Result<()> {
    let mut client = BufReader::new(stream);
    let head = read_head(&mut client).await?;
    let mut lines = head.split("\r\n");
    let request_line = lines.next().unwrap_or_default().to_owned();
    let headers: Vec<(String, String)> = lines
        .filter_map(|line| {
            line.split_once(':')
                .map(|(k, v)| (k.trim().to_owned(), v.trim().to_owned()))
        })
        .collect();

    let mut parts = request_line.split_whitespace();
    let (Some(method), Some(target)) = (parts.next(), parts.next()) else {
        return reply(client.get_mut(), 400, "Bad Request", "blocked").await;
    };

    if method.eq_ignore_ascii_case("CONNECT") {
        let Some((host, port)) = split_host_port(target) else {
            return reply(client.get_mut(), 400, "Bad Request", "blocked").await;
        };
        tunnel(client, &host, port, session).await
    } else {
        forward(client, method, target, headers, session).await
    }
}

async fn tunnel(mut client: BufReader<TcpStream>, host: &str, port: u16, session: Arc<Session>) -> std::io::Result<()> {
    let Some(addr) = validate(host, port, &session).await else {
        return reply(client.get_mut(), 403, "Forbidden", "blocked").await;
    };
    let Ok(_permit) = session.sockets.try_acquire() else {
        return reply(client.get_mut(), 503, "Service Unavailable", "limit").await;
    };
    let Ok(Ok(upstream)) = tokio::time::timeout(CONNECT_TIMEOUT, TcpStream::connect(addr)).await else {
        return reply(client.get_mut(), 502, "Bad Gateway", "error").await;
    };

    client
        .get_mut()
        .write_all(b"HTTP/1.1 200 Connection Established\r\n\r\n")
        .await?;
    let early = client.buffer().to_vec();
    let client = client.into_inner();
    let (mut upstream_read, mut upstream_write) = upstream.into_split();
    if !early.is_empty() {
        session.count(early.len());
        upstream_write.write_all(&early).await?;
    }
    let (mut client_read, mut client_write) = client.into_split();

    tokio::select! {
        _ = relay(&mut client_read, &mut upstream_write, &session) => {}
        _ = relay(&mut upstream_read, &mut client_write, &session) => {}
    }
    Ok(())
}

async fn forward(
    mut client: BufReader<TcpStream>,
    method: &str,
    target: &str,
    headers: Vec<(String, String)>,
    session: Arc<Session>,
) -> std::io::Result<()> {
    let Ok(url) = Url::parse(target) else {
        return reply(client.get_mut(), 400, "Bad Request", "blocked").await;
    };
    // The body is relayed as-is, so a chunked body would reach upstream without its framing...
    if headers
        .iter()
        .any(|(name, _)| name.eq_ignore_ascii_case("transfer-encoding"))
    {
        return reply(client.get_mut(), 400, "Bad Request", "blocked").await;
    }
    if url.scheme() != "http" || !url.username().is_empty() || url.password().is_some() {
        return reply(client.get_mut(), 403, "Forbidden", "blocked").await;
    }
    let host = url.host_str().unwrap_or_default().to_owned();
    let port = url.port().unwrap_or(80);
    let Some(addr) = validate(&host, port, &session).await else {
        return reply(client.get_mut(), 403, "Forbidden", "blocked").await;
    };
    let Ok(_permit) = session.sockets.try_acquire() else {
        return reply(client.get_mut(), 503, "Service Unavailable", "limit").await;
    };
    let Ok(Ok(mut upstream)) = tokio::time::timeout(CONNECT_TIMEOUT, TcpStream::connect(addr)).await else {
        return reply(client.get_mut(), 502, "Bad Gateway", "error").await;
    };

    let path = match url.query() {
        Some(query) => format!("{}?{query}", url.path()),
        None => url.path().to_owned(),
    };
    let host_header = match url.port() {
        Some(port) => format!("{host}:{port}"),
        None => host.clone(),
    };
    let mut head = format!("{method} {path} HTTP/1.1\r\nHost: {host_header}\r\n");
    for (name, value) in &headers {
        let lower = name.to_ascii_lowercase();
        if lower == "host" || HOP_BY_HOP.contains(&lower.as_str()) {
            continue;
        }
        head.push_str(&format!("{name}: {value}\r\n"));
    }
    head.push_str("Connection: close\r\n\r\n");
    session.count(head.len());
    upstream.write_all(head.as_bytes()).await?;

    let early = client.buffer().to_vec();
    if !early.is_empty() {
        session.count(early.len());
        upstream.write_all(&early).await?;
    }
    let client = client.into_inner();
    let (mut upstream_read, mut upstream_write) = upstream.into_split();
    let (mut client_read, mut client_write) = client.into_split();

    // Upstream closes after one response (Connection: close); so does the client connection...
    tokio::select! {
        _ = relay(&mut upstream_read, &mut client_write, &session) => {}
        _ = async {
            relay(&mut client_read, &mut upstream_write, &session).await;
            std::future::pending::<()>().await
        } => {}
    }
    Ok(())
}

/// Resolves the target once, refuses it unless the port is allowed and every address passes the policy,
/// and returns the checked address to connect to (no DNS rebinding window)...
async fn validate(host: &str, port: u16, session: &Session) -> Option<SocketAddr> {
    let name = host.trim_start_matches('[').trim_end_matches(']').trim_end_matches('.').to_ascii_lowercase();
    let allowed = session.policy.ports.contains(&port) && name != "localhost" && !name.ends_with(".localhost");
    let addrs: Vec<SocketAddr> = match allowed {
        true => match tokio::time::timeout(CONNECT_TIMEOUT, tokio::net::lookup_host((name.as_str(), port))).await {
            Ok(Ok(addrs)) => addrs.collect(),
            _ => Vec::new(),
        },
        false => Vec::new(),
    };

    if addrs.is_empty() || addrs.iter().any(|addr| session.policy.blocked_ip(addr.ip())) {
        session.block(host);
        return None;
    }

    addrs.into_iter().next()
}

async fn relay<R, W>(from: &mut R, to: &mut W, session: &Session)
where
    R: AsyncRead + Unpin,
    W: AsyncWrite + Unpin,
{
    let mut buffer = vec![0u8; 16 * 1024];
    loop {
        let read = match tokio::time::timeout(IDLE_TIMEOUT, from.read(&mut buffer)).await {
            Ok(Ok(0)) | Ok(Err(_)) | Err(_) => break,
            Ok(Ok(read)) => read,
        };
        if !session.count(read) || to.write_all(&buffer[..read]).await.is_err() {
            break;
        }
    }
    let _ = to.shutdown().await;
}

async fn read_head(client: &mut BufReader<TcpStream>) -> std::io::Result<String> {
    let mut head = String::new();
    loop {
        let mut line = String::new();
        let read = tokio::time::timeout(IDLE_TIMEOUT, client.read_line(&mut line))
            .await
            .map_err(|_| std::io::Error::other("timed out"))??;
        if read == 0 || head.len() + read > MAX_HEAD_BYTES {
            return Err(std::io::Error::other("bad request head"));
        }
        if line == "\r\n" || line == "\n" {
            return Ok(head);
        }
        head.push_str(line.trim_end_matches(['\r', '\n']));
        head.push_str("\r\n");
    }
}

/// `host:port` of a CONNECT request (IPv6 in brackets).
fn split_host_port(target: &str) -> Option<(String, u16)> {
    let (host, port) = target.rsplit_once(':')?;
    let port: u16 = port.parse().ok()?;
    if host.is_empty() || host.contains(['/', '@', ' ']) {
        return None;
    }
    // Normalize exotic IPv4 spellings (0x7f.1, 2130706433) the way the browser would...
    let parsed = Url::parse(&format!("http://{host}/")).ok()?;
    Some((parsed.host_str()?.to_owned(), port))
}

async fn reply(stream: &mut TcpStream, status: u16, text: &str, kind: &str) -> std::io::Result<()> {
    let response = format!(
        "HTTP/1.1 {status} {text}\r\n{EGRESS_HEADER}: {kind}\r\nContent-Length: 0\r\nConnection: close\r\n\r\n"
    );
    stream.write_all(response.as_bytes()).await?;
    stream.shutdown().await
}

#[cfg(test)]
mod tests {
    use super::*;

    async fn send(port: u16, request: &str) -> String {
        let mut stream = TcpStream::connect(("127.0.0.1", port)).await.unwrap();
        stream.write_all(request.as_bytes()).await.unwrap();
        let mut response = String::new();
        stream.read_to_string(&mut response).await.unwrap();
        response
    }

    #[tokio::test]
    async fn refuses_private_and_disallowed_targets() {
        let proxy = EgressProxy::start(Policy::default(), 1024 * 1024, 4).await.unwrap();

        for request in [
            "CONNECT 127.0.0.1:443 HTTP/1.1\r\n\r\n",
            "CONNECT localhost:443 HTTP/1.1\r\n\r\n",
            "CONNECT 0x7f.1:80 HTTP/1.1\r\n\r\n",
            "CONNECT example.com:22 HTTP/1.1\r\n\r\n",
            "GET http://169.254.169.254/latest/meta-data HTTP/1.1\r\n\r\n",
            "GET https://example.com/ HTTP/1.1\r\n\r\n",
        ] {
            let response = send(proxy.port, request).await;
            assert!(
                response.starts_with("HTTP/1.1 403") || response.starts_with("HTTP/1.1 400"),
                "{request}: {response}"
            );
            assert!(response.contains(EGRESS_HEADER), "{response}");
        }
        for host in ["127.0.0.1", "localhost", "example.com", "169.254.169.254"] {
            assert!(proxy.was_blocked(host), "{host}");
        }
    }

    #[test]
    fn splits_connect_targets() {
        assert_eq!(split_host_port("example.com:443"), Some(("example.com".into(), 443)));
        assert_eq!(split_host_port("[::1]:443"), Some(("[::1]".into(), 443)));
        assert_eq!(split_host_port("2130706433:80"), Some(("127.0.0.1".into(), 80)));
        assert_eq!(split_host_port("nope"), None);
    }
}
