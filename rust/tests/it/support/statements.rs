use std::mem;
use std::sync::{Arc, Mutex};

use laravel::db::{self, Driver};

// What the database is asked from now on.
pub struct Statements(Arc<Mutex<Vec<String>>>);

impl Statements {
    pub fn listen() -> Self {
        let statements: Arc<Mutex<Vec<String>>> = Arc::default();
        db::listen({
            let statements = Arc::clone(&statements);
            move |query| {
                let sql = query.sql.replace(['"', '`'], "").to_lowercase();
                statements.lock().unwrap().push(sql);
            }
        });

        Self(statements)
    }

    // Since the last look, from the start of the first transaction. In a test that is a savepoint
    // on some databases.
    pub fn of_the_transaction(&self) -> Vec<String> {
        let mut statements = mem::take(&mut *self.0.lock().unwrap());
        let start = statements
            .iter()
            .position(|sql| sql.starts_with("begin") || sql.starts_with("savepoint"))
            .expect("a transaction");

        statements.split_off(start + 1)
    }
}

#[track_caller]
pub fn assert_locks_a_report(sql: &str) {
    assert!(sql.starts_with("select"), "{sql}");
    assert!(sql.contains("from feedback_items"), "{sql}");

    // SQLite lets one transaction write at a time.
    let driver = db::default_connection().unwrap().driver();
    let has_locks = !matches!(driver, Driver::Sqlite);
    assert_eq!(sql.contains("for update"), has_locks, "{sql}");
}
