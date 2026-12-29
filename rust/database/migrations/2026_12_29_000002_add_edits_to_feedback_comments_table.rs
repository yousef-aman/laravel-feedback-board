use laravel::db::Transaction;

pub async fn migrate(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .alter("feedback_comments", |table| {
            table.string("body_format").length(16).nullable();
            table.timestamp("edited_at").nullable();
        })
        .await
}
