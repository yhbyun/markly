use laravel::config::search::Search;
use laravel::config::{self, Env};

/// Markly always runs a queue worker: index writes wait for it, and retry while the search engine
/// is down. `SEARCH_QUEUE=false` writes during the request, as the framework does by default.
#[config::section]
fn search(env: &Env) -> Search {
    let mut search = Search::from_env(env);
    search.queue = env.get("SEARCH_QUEUE").unwrap_or(true);

    search
}
