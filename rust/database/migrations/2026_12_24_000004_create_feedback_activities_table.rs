use laravel::db::Transaction;

pub async fn migrate(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .create("feedback_activities", |table| {
            table.id();
            table.foreign_id("feedback_item_id").index().constrained().cascade_on_delete();
            table.string("actor_type").nullable();
            table.string("actor_id").length(64).nullable();
            table.string("action");
            table.string("from_status").nullable();
            table.string("to_status").nullable();
            table.json("properties").nullable();
            table.timestamp("created_at").nullable();

            table.index(["actor_type", "actor_id"]);
        })
        .await
}
