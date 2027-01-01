use laravel::db::Transaction;

/// The model encrypts the URL: the URL alone lets anyone post to the user's channel.
pub async fn migrate(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .alter("users", |table| {
            table.text("slack_webhook_url").nullable();
        })
        .await?;

    Ok(())
}
