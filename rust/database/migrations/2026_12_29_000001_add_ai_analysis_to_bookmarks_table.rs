use laravel::db::Transaction;

pub async fn migrate(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .alter("bookmarks", |table| {
            // none | pending | ready | failed, like thumbnail_status.
            table.string("ai_status").default("none");
            table.json("suggested_tags").nullable();
        })
        .await?;

    Ok(())
}
