use laravel::db::Transaction;

pub async fn migrate(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .create("bookmarks", |table| {
            table.id();
            table.foreign_id("user_id").constrained().cascade_on_delete();
            table.text("url");
            table.string("title");
            table.text("description").nullable();
            table.text("favicon_url").nullable();
            // Screenshot state: none (not requested), pending, ready, failed...
            table.string("thumbnail_status").default("none").index();
            table.string("thumbnail_path").nullable();
            table.boolean("is_favorite").default(false);
            table.boolean("is_public").default(false);
            table.string("share_token").nullable().unique();
            table.timestamps();

            table.index(["user_id", "created_at", "id"]);
        })
        .await?;

    tx.schema()
        .create("tags", |table| {
            table.id();
            table.foreign_id("user_id").constrained().cascade_on_delete();
            table.string("name");

            table.unique(["user_id", "name"]);
        })
        .await?;

    tx.schema()
        .create("bookmark_tag", |table| {
            table.foreign_id("bookmark_id").constrained().cascade_on_delete();
            table.foreign_id("tag_id").constrained().cascade_on_delete();

            table.unique(["bookmark_id", "tag_id"]);
            table.index(["tag_id"]);
        })
        .await
}
