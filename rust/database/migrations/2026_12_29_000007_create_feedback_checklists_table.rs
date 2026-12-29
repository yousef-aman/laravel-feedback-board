use laravel::db::Transaction;

pub async fn migrate(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .create("feedback_checklists", |table| {
            table.id();
            table.foreign_id("feedback_item_id").index().constrained().cascade_on_delete();
            table.string("title").length(120);
            table.timestamps();
        })
        .await
}
