use laravel::model::model;
use laravel::time::Timestamp;

use crate::files;

/// A file of a report, or of one of its comments.
#[model]
pub struct FeedbackAttachment {
    pub id: i64,
    pub feedback_item_id: i64,
    pub feedback_comment_id: Option<i64>,
    pub disk: String,
    pub path: String,
    pub original_name: String,
    pub mime: Option<String>,
    #[default]
    pub size: i64,
    pub created_at: Timestamp,
    pub updated_at: Timestamp,
}

impl FeedbackAttachment {
    pub fn is_image(&self) -> bool {
        files::is_image(self.mime.as_deref(), &self.original_name)
    }
}
