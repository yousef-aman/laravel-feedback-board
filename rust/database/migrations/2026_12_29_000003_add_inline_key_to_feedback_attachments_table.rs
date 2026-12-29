use laravel::db::Transaction;

pub async fn migrate(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .alter("feedback_attachments", |table| {
            table.string("inline_key").length(32).nullable();
        })
        .await
}
