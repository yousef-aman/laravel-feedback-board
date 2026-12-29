use laravel::db::Transaction;

pub async fn migrate(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .create("feedback_labels", |table| {
            table.id();
            table.string("name").length(50);
            table.string("color").length(16);
            table.timestamps();
        })
        .await
}
