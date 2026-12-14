//! Real sockets: the resolver check is what stops a name that resolves to loopback, and no fake sees it.

use std::net::{IpAddr, Ipv4Addr};
use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use app::support::fetch::{FetchError, Fetcher, Policy};
use laravel::testing::prelude::*;
use tokio::io::{AsyncReadExt, AsyncWriteExt};

/// A local server answering every request with `body`; returns its port and a hit counter...
async fn serve(body: Vec<u8>) -> (u16, Arc<AtomicUsize>) {
    let listener = tokio::net::TcpListener::bind("127.0.0.1:0").await.unwrap();
    let port = listener.local_addr().unwrap().port();
    let hits = Arc::new(AtomicUsize::new(0));
    let counter = hits.clone();

    tokio::spawn(async move {
        loop {
            let Ok((mut socket, _)) = listener.accept().await else { continue };
            counter.fetch_add(1, Ordering::SeqCst);
            let body = body.clone();
            tokio::spawn(async move {
                let mut buf = [0u8; 2048];
                let _ = socket.read(&mut buf).await;
                let head = format!(
                    "HTTP/1.1 200 OK\r\ncontent-type: text/html\r\ncontent-length: {}\r\nconnection: close\r\n\r\n",
                    body.len()
                );
                let _ = socket.write_all(head.as_bytes()).await;
                let _ = socket.write_all(&body).await;
            });
        }
    });

    (port, hits)
}

#[laravel::test]
async fn a_name_that_resolves_to_loopback_is_stopped_before_connecting(_app: Application) {
    let (port, hits) = serve(b"internal secret".to_vec()).await;
    let fetcher = Fetcher::new(Policy { ports: vec![port], ..Policy::default() });

    // "localhost." (trailing dot) gets past the host-name check on purpose...
    for url in [format!("http://localhost.:{port}/"), format!("http://127.0.0.1.nip.io:{port}/")] {
        let result = fetcher.get(&url, "*/*").await;

        assert!(matches!(result, Err(FetchError::Blocked(_))), "{url}: {:?}", result.err());
    }
    assert_eq!(hits.load(Ordering::SeqCst), 0, "the internal server received a request");
}

#[laravel::test]
async fn a_big_page_is_cut_at_the_limit_and_still_read(_app: Application) {
    let mut body = b"<title>Big</title>".to_vec();
    body.resize(5_000_000, b'x');
    let (port, _) = serve(body).await;

    // Trust loopback here only, to have a server to talk to...
    let fetcher = Fetcher::new(Policy {
        ports: vec![port],
        trusted: vec![IpAddr::V4(Ipv4Addr::LOCALHOST)],
        max_bytes: 100_000,
        ..Policy::default()
    });

    let page = fetcher.get(&format!("http://127.0.0.1:{port}/"), "*/*").await.unwrap();

    assert_eq!(page.body.len(), 100_000);
    assert!(page.body.starts_with(b"<title>Big</title>"));
}
