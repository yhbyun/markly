use laravel::db::Transaction;

pub async fn migrate(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    // One row per model run: a question or one half of a page analysis.
    tx.schema()
        .create("ai_usages", |table| {
            table.id();
            table.foreign_id("user_id").constrained().cascade_on_delete();
            table.string("feature");
            table.string("model").nullable();
            table.integer("input_tokens");
            table.integer("output_tokens");
            table.timestamp("created_at").use_current();

            table.index(["user_id", "created_at"]);
        })
        .await?;

    Ok(())
}
