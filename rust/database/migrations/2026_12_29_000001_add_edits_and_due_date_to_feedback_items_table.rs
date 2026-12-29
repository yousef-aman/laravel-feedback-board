use laravel::db::Transaction;

pub async fn migrate(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .alter("feedback_items", |table| {
            table.string("description_format").length(16).nullable();
            table.timestamp("edited_at").nullable();
            table.date("due_on").nullable();
        })
        .await
}
