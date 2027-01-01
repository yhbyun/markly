use laravel::config::cache::{Cache, StoreConfig};
use laravel::config::{self, Env};

/// The built-in `failover` store tries the database, then memory. Markly's tries Redis first, so
/// `CACHE_STORE=failover` with Redis running uses Redis and falls back to the database when it's
/// down. `CACHE_FAILOVER_STORES` changes the list, as it does in the PHP and Go apps.
#[config::section]
fn cache(env: &Env) -> Cache {
    let mut cache = Cache::from_env(env);
    let stores = env.get::<String>("CACHE_FAILOVER_STORES").unwrap_or_else(|| "redis,database".into());
    cache.add_store("failover", StoreConfig::failover(stores.split(',').map(str::trim)));

    cache
}
