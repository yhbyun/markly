use laravel::db::Transaction;

pub async fn migrate(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .alter("bookmarks", |table| {
            table.text("summary").nullable();
            table.timestamp("summarized_at").nullable();
        })
        .await?;

    Ok(())
}
