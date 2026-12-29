use laravel::model::{HasMany, model};
use laravel::time::Timestamp;

#[model]
pub struct FeedbackChecklist {
    pub id: i64,
    pub feedback_item_id: i64,
    pub title: String,
    pub created_at: Timestamp,
    pub updated_at: Timestamp,

    #[has_many]
    pub tasks: HasMany<FeedbackTask>,
}

#[model]
pub struct FeedbackTask {
    pub id: i64,
    pub feedback_checklist_id: i64,
    pub text: String,
    #[default]
    pub done: bool,
    // From 1, in the order of the list.
    pub position: i64,
    pub created_at: Timestamp,
    pub updated_at: Timestamp,
}
