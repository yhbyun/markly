use laravel::config::Section;

#[derive(Debug, Clone, Section)]
pub struct Markly {
    #[env("GOOGLE_CLIENT_ID")]
    pub google_client_id: Option<String>,
    #[env("GOOGLE_CLIENT_SECRET")]
    pub google_client_secret: Option<String>,
}

impl Markly {
    /// Whether Google OAuth credentials are set: the login page shows the button only then...
    pub fn google_login(&self) -> bool {
        let set = |value: &Option<String>| value.as_deref().is_some_and(|v| !v.trim().is_empty());

        set(&self.google_client_id) && set(&self.google_client_secret)
    }
}
