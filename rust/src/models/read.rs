use laravel::model::model;
use laravel::time::Timestamp;

#[model]
pub struct FeedbackRead {
    pub id: i64,
    // `None` is for the first time that a developer opened the board.
    pub feedback_item_id: Option<i64>,
    pub reader_type: String,
    pub reader_id: String,
    pub read_at: Timestamp,
}
