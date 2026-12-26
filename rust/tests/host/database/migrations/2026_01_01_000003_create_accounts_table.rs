use laravel::db::Transaction;

pub async fn migrate(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .create("accounts", |table| {
            table.string("code").primary();
            table.string("email").unique();
            table.string("password");
            table.string("remember_token").nullable();
        })
        .await
}
