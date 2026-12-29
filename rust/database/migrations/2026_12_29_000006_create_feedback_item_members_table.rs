use laravel::db::Transaction;

pub async fn migrate(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .create("feedback_item_members", |table| {
            table.id();
            table.foreign_id("feedback_item_id").constrained().cascade_on_delete();
            table.string("member_type");
            table.string("member_id");

            table
                .unique(["feedback_item_id", "member_type", "member_id"])
                .name("feedback_item_members_unique");
        })
        .await
}
