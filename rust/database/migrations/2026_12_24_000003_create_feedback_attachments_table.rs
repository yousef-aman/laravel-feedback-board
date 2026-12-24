use laravel::db::Transaction;

pub async fn migrate(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .create("feedback_attachments", |table| {
            table.id();
            table.foreign_id("feedback_item_id").index().constrained().cascade_on_delete();
            table
                .foreign_id("feedback_comment_id")
                .nullable()
                .index()
                .constrained()
                .cascade_on_delete();
            table.string("disk");
            table.string("path");
            table.string("original_name");
            table.string("mime").nullable();
            table.big_integer("size").unsigned().default(0);
            table.timestamps();
        })
        .await
}
