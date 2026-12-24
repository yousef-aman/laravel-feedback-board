use laravel::db::Transaction;

pub async fn migrate(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .create("feedback_agent_keys", |table| {
            table.id();
            table.string("owner_type");
            table.string("owner_id").length(64);
            table.string("name").length(60);
            table.string("level").length(16).default("notes");
            table.char("key_hash").length(64).unique();
            table.timestamp("last_used_at").nullable();
            table.timestamps();

            table.index(["owner_type", "owner_id"]);
        })
        .await
}
