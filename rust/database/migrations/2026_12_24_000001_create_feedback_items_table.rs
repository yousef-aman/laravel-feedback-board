use laravel::db::Transaction;

pub async fn migrate(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .create("feedback_items", |table| {
            table.id();
            table.string("project").default("default").index();
            table.string("reporter_type").nullable();
            table.string("reporter_id").nullable();
            table.string("reporter_name").nullable();
            table.string("reporter_email").nullable();
            table.string("title");
            table.text("description").nullable();
            table.string("type").default("bug");
            table.string("status").default("new").index();
            table.string("priority").nullable();
            table.string("assignee_type").nullable();
            table.string("assignee_id").nullable();
            table.json("meta").nullable();
            table.json("external_refs").nullable();
            table.json("ai_state").nullable();
            table.timestamp("resolved_at").nullable();
            table.timestamps();
            table.timestamp("reporter_read_at").nullable();
            table.timestamp("reporter_activity_at").nullable();
            table.string("reporter_answer").length(16).nullable();
            table.timestamp("reporter_answered_at").nullable();
            table.big_integer("board_position").nullable();

            table.index(["reporter_type", "reporter_id"]);
            table.index(["assignee_type", "assignee_id"]);
        })
        .await
}
