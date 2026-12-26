use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use laravel::db;

// The statements that have this text.
pub fn count_queries(about: &'static str) -> Arc<AtomicUsize> {
    let count: Arc<AtomicUsize> = Arc::default();
    db::listen({
        let count = Arc::clone(&count);
        move |query| {
            if query.sql.contains(about) {
                count.fetch_add(1, Ordering::Relaxed);
            }
        }
    });

    count
}
