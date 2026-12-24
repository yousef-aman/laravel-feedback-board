use laravel::db::Transaction;

pub async fn migrate(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .create("users", |table| {
            table.id();
            table.string("name");
            table.string("email").unique();
            table.string("locale").nullable();
            table.boolean("is_developer").default(false);
            table.boolean("can_report").default(true);
            table.string("password");
            table.string("remember_token").nullable();
        })
        .await
}
