use laravel::config::Section;

#[derive(Debug, Clone, Section)]
pub struct Markly {
    #[env("GOOGLE_CLIENT_ID")]
    pub google_client_id: Option<String>,
    #[env("GOOGLE_CLIENT_SECRET")]
    pub google_client_secret: Option<String>,
    /// Empty: the first of /usr/bin/chromium, /usr/bin/chromium-browser, /usr/bin/google-chrome...
    #[env("CHROMIUM_PATH")]
    pub chromium_path: Option<String>,
    /// Only when the worker runs as root, which needs Chromium's --no-sandbox...
    #[env("SCREENSHOT_ALLOW_NO_SANDBOX", default = false)]
    pub screenshot_allow_no_sandbox: bool,
    /// Comma-separated addresses or networks of the TLS proxy in front of the server; empty trusts none...
    #[env("TRUSTED_PROXIES", default = "")]
    pub trusted_proxies: String,
    /// Tokens (input plus output) each user may spend on model calls in any 24 hours; past it,
    /// questions and page analyses wait. See `support::ai_budget`.
    #[env("AI_TOKENS_PER_DAY", default = 100_000)]
    pub ai_tokens_per_day: u64,
    /// What a pasted Slack webhook must start with. The server posts to the URL, so it stays
    /// Slack's host unless a local stand-in is being tested.
    #[env("SLACK_WEBHOOK_PREFIX", default = "https://hooks.slack.com/services/")]
    pub slack_webhook_prefix: String,
}

impl Markly {
    /// Whether Google OAuth credentials are set: the login page shows the button only then...
    pub fn google_login(&self) -> bool {
        let set = |value: &Option<String>| value.as_deref().is_some_and(|v| !v.trim().is_empty());

        set(&self.google_client_id) && set(&self.google_client_secret)
    }
}
