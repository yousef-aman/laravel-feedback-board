use laravel::db::Transaction;

pub async fn migrate(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .create("feedback_comments", |table| {
            table.id();
            table.foreign_id("feedback_item_id").constrained().cascade_on_delete();
            table.string("author_type").nullable();
            table.string("author_id").length(64).nullable();
            table.string("author_role").default("developer");
            table.text("body");
            table.boolean("is_internal").default(false).index();
            table.timestamps();

            table.index(["author_type", "author_id"]);
            table
                .index(["feedback_item_id", "is_internal", "created_at"])
                .name("feedback_comments_unread_index");
        })
        .await
}
