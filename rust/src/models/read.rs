use laravel::model::model;
use laravel::time::Timestamp;

/// When a developer last read a report, or first opened the board when there is no report.
#[model]
pub struct FeedbackRead {
    pub id: i64,
    pub feedback_item_id: Option<i64>,
    pub reader_type: String,
    pub reader_id: String,
    pub read_at: Timestamp,
}
