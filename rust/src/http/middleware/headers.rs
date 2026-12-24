use laravel::config::Section;
use laravel::config::app::App;
use laravel::http::{Next, Request, Response, middleware};

const POLICY: &[&str] = &[
    "default-src 'self'",
    "base-uri 'self'",
    "form-action 'self'",
    "frame-ancestors 'self'",
    "object-src 'none'",
    "script-src 'self'",
    // React sets style attributes (card colours)...
    "style-src 'self' 'unsafe-inline'",
    "font-src 'self' https: data:",
    // Favicons of saved pages come from anywhere...
    "img-src 'self' data: https: http:",
    "connect-src 'self'",
];

/// Adds what Laravel's built-in SecurityHeaders (X-Frame-Options, nosniff) leaves to the application: a
/// referrer policy everywhere and, in production, a Content Security Policy (Vite's dev server serves
/// scripts from another origin). Nothing from Google: the login is a server redirect...
#[middleware]
pub async fn security_headers(app: Section<App>, request: Request, next: Next) -> Response {
    // Only over https: on plain http the browser would rewrite our own redirects to https and fail...
    let secure = request.is_secure();
    let response = next.run(request).await.with_header("referrer-policy", "strict-origin-when-cross-origin");
    if !app.env.is_production() {
        return response;
    }

    let mut csp = POLICY.join("; ");
    if secure {
        csp.push_str("; upgrade-insecure-requests");
    }

    response.with_header("content-security-policy", csp)
}
