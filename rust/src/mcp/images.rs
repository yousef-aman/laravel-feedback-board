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

#[cfg(test)]
mod tests {
    use laravel::Application;
    use laravel::db::{self, col, values};
    use laravel::model::create;

    use super::*;
    use crate::factories::developer;
    use crate::mcp::testing::with_send;
    use crate::models::FeedbackItem;
    use crate::support::with_agents;

    fn two_a_page() -> Application {
        with_agents("off")
            .with_config(|config, _| {
                let mcp = config.section_mut::<McpSettings>();
                mcp.max_images = 2;
                mcp.max_image_kb = 100_000;
            })
            .create()
    }

    struct Files {
        report: FeedbackItem,
    }

    impl Files {
        async fn new() -> laravel::Result<Self> {
            storage::fake("local")?;
            let report = FeedbackItem::factory().create().await?;

            Ok(Self { report })
        }

        async fn add(&self, name: &str, kilobytes: i64) -> laravel::Result<FeedbackAttachment> {
            storage::disk("local")?.put(name, name).await?;
            create!(FeedbackAttachment::factory().on(&self.report) {
                path: name,
                original_name: name,
                size: kilobytes * 1024,
            })
            .await
        }

        // The names of the images, those that are left out, and whether there are more.
        async fn page(&self, number: i64) -> laravel::Result<(Vec<String>, Vec<String>, bool)> {
            let page = page(self.report.id, number).await?;
            let images = page.images.into_iter().map(|image| {
                assert_eq!(image.bytes, image.file.path.as_bytes());
                image.file.original_name
            });
            let skipped = page
                .skipped
                .into_iter()
                .map(|(file, reason)| format!("{} {reason}", file.original_name));

            Ok((images.collect(), skipped.collect(), page.has_more))
        }
    }

    fn found(
        images: &[&str],
        skipped: &[&str],
        has_more: bool,
    ) -> (Vec<String>, Vec<String>, bool) {
        let owned = |names: &[&str]| names.iter().map(|name| (*name).to_owned()).collect();

        (owned(images), owned(skipped), has_more)
    }

    #[laravel::test(app = two_a_page)]
    async fn an_image_that_cant_be_shown_takes_no_place() -> laravel::Result<()> {
        let files = Files::new().await?;
        files.add("a", 1).await?;
        files.add("huge", 9 * 1024).await?;
        files.add("b", 1).await?;
        let gone = files.add("gone", 1).await?;
        let elsewhere = files.add("elsewhere", 1).await?;
        files.add("c", 1).await?;
        storage::disk("local")?.delete(&gone.path).await?;
        move_to(&elsewhere, "former").await?;

        assert_eq!(
            files.page(1).await?,
            found(
                &["a", "b"],
                &["huge too_large", "gone missing", "elsewhere missing"],
                true
            )
        );
        assert_eq!(files.page(2).await?, found(&["c"], &[], false));
        assert_eq!(files.page(3).await?, found(&[], &[], false));
        Ok(())
    }

    #[laravel::test(app = with_send)]
    async fn an_answer_has_at_most_eight_megabytes_of_images() -> laravel::Result<()> {
        let files = Files::new().await?;
        for name in ["a", "b", "c"] {
            files.add(name, 3000).await?;
        }

        assert_eq!(files.page(1).await?, found(&["a", "b"], &[], true));
        assert_eq!(files.page(2).await?, found(&["c"], &[], false));
        Ok(())
    }

    #[laravel::test(app = two_a_page)]
    async fn only_pictures_that_an_agent_can_see_are_images() -> laravel::Result<()> {
        let files = Files::new().await?;
        for (name, mime) in [("a.pdf", "application/pdf"), ("a.svg", "image/svg+xml")] {
            files.add(name, 1).await?;
            db::table("feedback_attachments")
                .filter(col("path").eq(name))
                .update(values! { mime: mime })
                .await?;
        }

        assert_eq!(files.page(1).await?, found(&[], &[], false));
        Ok(())
    }

    #[laravel::test(app = two_a_page)]
    async fn the_images_of_the_report_are_before_those_of_its_thread() -> laravel::Result<()> {
        let files = Files::new().await?;
        let author = developer().await?;
        let comment = FeedbackComment::factory()
            .on(&files.report)
            .by(&author)
            .create()
            .await?;
        create!(FeedbackAttachment::factory().on(&files.report) {
            feedback_comment_id: Some(comment.id),
            path: "in the thread",
            original_name: "in the thread",
        })
        .await?;
        storage::disk("local")?
            .put("in the thread", "in the thread")
            .await?;
        files.add("of the report", 1).await?;

        assert_eq!(
            files.page(1).await?,
            found(&["of the report", "in the thread"], &[], false)
        );
        Ok(())
    }

    async fn move_to(file: &FeedbackAttachment, disk: &str) -> laravel::Result<()> {
        db::table("feedback_attachments")
            .filter(col("id").eq(file.id))
            .update(values! { disk: disk })
            .await?;

        Ok(())
    }
}
