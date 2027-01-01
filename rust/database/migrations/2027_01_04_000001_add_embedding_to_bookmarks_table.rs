use laravel::db::{Driver, Transaction};

/// Laravel stores each bookmark's embedding here when the search engine is the database. Only
/// PostgreSQL and MariaDB have a vector column and can search by it; SQLite keeps the text, so a
/// sync still works there, and searches stay text searches.
pub async fn migrate(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    let driver = tx.driver();
    tx.schema()
        .alter("bookmarks", |table| match driver {
            Driver::Postgres | Driver::MariaDb => {
                table.vector("embedding", 768).nullable();
            }
            _ => {
                table.text("embedding").nullable();
            }
        })
        .await?;

    Ok(())
}
