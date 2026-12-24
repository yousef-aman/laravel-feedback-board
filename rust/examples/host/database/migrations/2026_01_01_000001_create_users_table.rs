use laravel::db::Transaction;

pub async fn migrate(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .create("users", |table| {
            table.id();
            table.string("name");
            table.string("email").unique();
            table.boolean("is_admin").default(false);
            table.string("password");
            table.string("remember_token").nullable();
        })
        .await
}
