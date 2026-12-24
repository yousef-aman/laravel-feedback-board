use laravel::db::Transaction;

pub async fn migrate(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .create("feedback_reads", |table| {
            table.id();
            // NULL marks a developer's first visit to the board.
            table
                .foreign_id("feedback_item_id")
                .nullable()
                .constrained()
                .cascade_on_delete();
            table.string("reader_type");
            table.string("reader_id").length(64);
            table.timestamp("read_at");

            table
                .unique(["reader_type", "reader_id", "feedback_item_id"])
                .name("feedback_reads_reader_item_unique");
        })
        .await
}
