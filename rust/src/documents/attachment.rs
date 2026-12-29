use laravel::prelude::*;
use serde_json::{Value, json};

use crate::http::attachments;
use crate::models::FeedbackAttachment;
use crate::time::iso;

pub fn attachment(file: &FeedbackAttachment) -> laravel::Result<Value> {
    Ok(json!({
        "id": file.id,
        "name": file.original_name,
        "url": route!(attachments::show, [("feedback_attachment", file.id)])?,
        "image": file.is_image(),
        "key": file.inline_key,
        "size": file.size,
        "created_at": iso(file.created_at),
    }))
}

pub fn attachments(files: &[FeedbackAttachment]) -> laravel::Result<Vec<Value>> {
    files.iter().map(attachment).collect()
}
