use laravel::db::Transaction;

pub async fn migrate(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .create("feedback_prepared_replies", |table| {
            table.id();
            table
                .foreign_id("feedback_item_id")
                .constrained()
                .cascade_on_delete()
                .name("feedback_prepared_replies_item_foreign");
            table.string("outcome").length(16);
            table.text("body");
            table.string("state").length(16);
            table.string("commit_sha").length(64).nullable();
            table.big_integer("agent_key_id").unsigned().nullable();
            table.string("agent_key_name").length(60);
            table.string("prepared_by_type");
            table.string("prepared_by_id").length(64);
            table.string("approved_by_type").nullable();
            table.string("approved_by_id").length(64).nullable();
            table.string("approved_via").length(16).nullable();
            table.timestamp("approved_at").nullable();
            table.string("sent_via").length(16).nullable();
            table.timestamp("sent_at").nullable();
            table.big_integer("feedback_comment_id").unsigned().nullable();
            table.string("image_disk").nullable();
            table.string("image_path").nullable();
            table.string("image_name").nullable();
            table.string("image_mime").nullable();
            table.integer("image_size").unsigned().nullable();
            table.char("upload_token_hash").length(64).nullable();
            table.timestamp("upload_expires_at").nullable();
            table.timestamps();

            table
                .index(["prepared_by_type", "prepared_by_id"])
                .name("feedback_prepared_replies_prepared_by_index");
            table
                .index(["approved_by_type", "approved_by_id"])
                .name("feedback_prepared_replies_approved_by_index");
            table
                .index(["feedback_item_id", "state"])
                .name("feedback_prepared_replies_item_state_index");
        })
        .await
}
