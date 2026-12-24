use laravel::storage;

use super::presenter::IMAGE_TYPES;
use crate::models::{FeedbackAttachment, FeedbackComment};
use crate::settings::McpSettings;

// An agent's client refuses a much larger answer.
const MOST_BYTES: u64 = 8 * 1024 * 1024;

#[derive(Default)]
pub struct Page {
    pub images: Vec<Image>,
    pub skipped: Vec<(FeedbackAttachment, &'static str)>,
    pub has_more: bool,
}

pub struct Image {
    pub file: FeedbackAttachment,
    pub bytes: Vec<u8>,
}

pub async fn page(report_id: i64, number: i64) -> laravel::Result<Page> {
    let mcp = laravel::config().section::<McpSettings>().clone();
    let most_images = mcp.max_images.max(1);
    let largest = mcp.max_image_kb.saturating_mul(1024).min(MOST_BYTES);

    let mut page = Page::default();
    let (mut current, mut images, mut bytes) = (1, 0, 0);
    for file in in_order(report_id).await? {
        let size = u64::try_from(file.size).unwrap_or_default();
        let reason = match size > largest {
            true => Some("too_large"),
            false if !exists(&file).await? => Some("missing"),
            false => None,
        };
        if let Some(reason) = reason {
            if current == number {
                page.skipped.push((file, reason));
            }
            continue;
        }

        if images == most_images || bytes + size > MOST_BYTES {
            if current == number {
                page.has_more = true;
                break;
            }
            (current, images, bytes) = (current + 1, 0, 0);
        }
        images += 1;
        bytes += size;
        if current == number {
            let bytes = storage::disk(&file.disk)?.get(&file.path).await?.to_vec();
            page.images.push(Image { file, bytes });
        }
    }

    Ok(page)
}

// The files of the report itself are first, and then those of its thread, oldest first.
async fn in_order(report_id: i64) -> laravel::Result<Vec<FeedbackAttachment>> {
    let thread = FeedbackComment::query()
        .filter(FeedbackComment::feedback_item_id.eq(report_id))
        .order_by(FeedbackComment::created_at)
        .order_by(FeedbackComment::id)
        .pluck(FeedbackComment::id)
        .await?;
    let mut files = FeedbackAttachment::query()
        .filter(FeedbackAttachment::feedback_item_id.eq(report_id))
        .filter(FeedbackAttachment::mime.is_in(IMAGE_TYPES))
        .order_by(FeedbackAttachment::id)
        .get()
        .await?;
    files.sort_by_key(|file| {
        file.feedback_comment_id
            .map(|comment| thread.iter().position(|id| *id == comment))
    });

    Ok(files)
}

// A disk that the application no longer has can't hold the file.
async fn exists(file: &FeedbackAttachment) -> laravel::Result<bool> {
    match storage::disk(&file.disk) {
        Ok(disk) => disk.exists(&file.path).await,
        Err(_) => Ok(false),
    }
}
