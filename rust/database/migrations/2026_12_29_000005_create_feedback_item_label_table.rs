use laravel::db::Transaction;

pub async fn migrate(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .create("feedback_item_label", |table| {
            table.foreign_id("feedback_item_id").constrained().cascade_on_delete();
            table.foreign_id("feedback_label_id").index().constrained().cascade_on_delete();

            table.primary(["feedback_item_id", "feedback_label_id"]);
        })
        .await
}
