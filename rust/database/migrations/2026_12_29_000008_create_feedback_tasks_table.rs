use laravel::db::Transaction;

pub async fn migrate(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .create("feedback_tasks", |table| {
            table.id();
            table.foreign_id("feedback_checklist_id").index().constrained().cascade_on_delete();
            table.string("text").length(500);
            table.boolean("done").default(false);
            table.integer("position").unsigned();
            table.timestamps();
        })
        .await
}
