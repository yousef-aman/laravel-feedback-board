mod kind;
mod metadata;

use laravel::db::{self, Condition};
use laravel::http::UploadedFile;
use laravel::model::create;
use laravel::storage::{self, Disk};
use laravel::time::ToSpan;
use laravel::validation::invalid;
use laravel::{str, task};

use crate::current_user::CurrentUser;
use crate::models::{FeedbackAttachment, FeedbackItem, FeedbackPreparedReply};
use crate::settings::Settings;
use crate::texts::Words;
use kind::Kind;
pub use kind::{IMAGES, is_image};

const MAX_NAME: usize = 255;
const MAX_EXTENSION: usize = 20;

pub struct Upload {
    file: UploadedFile,
    kind: Kind,
    key: Option<String>,
}

impl Upload {
    pub async fn check(
        file: UploadedFile,
        allowed: &[impl AsRef<str>],
        words: &Words,
    ) -> laravel::Result<Self> {
        let config = laravel::config();
        let settings = config.section::<Settings>();
        let name = file.client_name().to_owned();

        let Some(upload) = Self::of_type(file, allowed).await? else {
            invalid!(file => words.fill("form.file_type_not_allowed", &[("name", &name)]));
        };
        if upload.size() > settings.max_bytes() {
            let size = settings.max_megabytes();
            invalid!(file => words.fill("form.file_too_large", &[("name", &name), ("size", &size)]));
        }

        Ok(upload)
    }

    pub async fn of_type(
        file: UploadedFile,
        allowed: &[impl AsRef<str>],
    ) -> laravel::Result<Option<Self>> {
        let kind = kind::allowed_kind(&file, allowed).await?;

        Ok(kind.map(|kind| Self {
            file,
            kind,
            key: None,
        }))
    }

    // The name that the text has for an image between its lines.
    pub fn with_key(mut self, key: Option<String>) -> Self {
        self.key = key.filter(|_| is_image(Some(&self.kind.mime), self.file.client_name()));
        self
    }

    pub fn size(&self) -> u64 {
        self.file.size()
    }

    fn place(&self, report_id: i64) -> laravel::Result<StoredFile> {
        let config = laravel::config();
        let settings = config.section::<Settings>();
        let name = format!("{}.{}", str::random(40), self.kind.extension);
        let path = format!("{}/{report_id}/{name}", settings.directory);

        Ok(StoredFile {
            report_id,
            disk: settings.disk.clone(),
            path: path.trim_start_matches('/').to_owned(),
            name: shortened(self.file.client_name()),
            mime: self.kind.mime.clone(),
            size: self.file.size().try_into()?,
            key: self.key.clone(),
        })
    }

    async fn write(&self, place: &mut StoredFile) -> laravel::Result<()> {
        let disk = storage::disk(&place.disk)?;
        let strips = laravel::config().section::<Settings>().strip_metadata;
        let clean = if strips && metadata::is_removable(&place.mime) {
            metadata::remove(&self.file.bytes().await?)
        } else {
            None
        };

        if let Some(picture) = clean {
            place.size = picture.len().try_into()?;
            disk.put(&place.path, picture).await?;
        } else {
            let (directory, name) = place.path.rsplit_once('/').unwrap_or(("", &place.path));
            disk.put_file_as(directory, &self.file, name).await?;
        }

        Ok(())
    }
}

#[derive(Clone)]
pub struct StoredFile {
    report_id: i64,
    pub disk: String,
    pub path: String,
    name: String,
    pub mime: String,
    pub size: i64,
    key: Option<String>,
}

impl StoredFile {
    pub async fn save(&self, comment_id: Option<i64>) -> laravel::Result<FeedbackAttachment> {
        create!(FeedbackAttachment {
            feedback_item_id: self.report_id,
            feedback_comment_id: comment_id,
            disk: &self.disk,
            path: &self.path,
            original_name: &self.name,
            mime: Some(&self.mime),
            size: self.size,
            inline_key: self.key.as_ref(),
        })
        .await
    }

    // The row can be there after all, when the connection was lost during the commit.
    async fn discard(&self) -> laravel::Result<()> {
        let is_attached = FeedbackAttachment::query()
            .filter(FeedbackAttachment::path.eq(&self.path))
            .use_write_connection()
            .exists();
        let is_prepared = FeedbackPreparedReply::query()
            .filter(db::col("image_path").eq(&self.path))
            .use_write_connection()
            .exists();
        if !is_attached.await? && !is_prepared.await? {
            storage::disk(&self.disk)?.delete(&self.path).await?;
        }

        Ok(())
    }
}

// A request that takes too long is cut off, and nobody else knows about its file.
struct Unsaved(Option<StoredFile>);

impl Drop for Unsaved {
    fn drop(&mut self) {
        let Some(file) = self.0.take() else { return };
        let discarding = task::background(async move {
            // A commit that had begun still ends.
            task::sleep(1.seconds()).await;

            file.discard().await
        });
        if let Err(error) = discarding {
            laravel::report(error);
        }
    }
}

pub async fn store_with<T>(
    report_id: i64,
    upload: Upload,
    save: impl AsyncFnOnce(&StoredFile) -> laravel::Result<T>,
) -> laravel::Result<T> {
    let mut file = upload.place(report_id)?;
    let mut unsaved = Unsaved(Some(file.clone()));
    // The file is written first, because a slow disk would keep the report locked.
    let written = upload.write(&mut file).await;
    if let Err(error) = written {
        unsaved.0 = None;
        return Err(error);
    }
    let saved = db::transaction(async |_| save(&file).await).await;
    unsaved.0 = None;
    if saved.is_err()
        && let Err(error) = file.discard().await
    {
        laravel::report(error);
    }

    saved
}

// `reporter` is who sends it, unless a developer does.
pub async fn add(
    report_id: i64,
    comment_id: Option<i64>,
    reporter: Option<CurrentUser>,
    upload: Upload,
    words: Words,
) -> laravel::Result<FeedbackAttachment> {
    let max_files = laravel::config().section::<Settings>().max_files;
    let same_place = match comment_id {
        Some(id) => FeedbackAttachment::feedback_comment_id.eq(id),
        None => FeedbackAttachment::feedback_comment_id.is_null(),
    };

    store_with(report_id, upload, async |file| {
        // Two uploads at once would both count the files before the other one's is there.
        match &reporter {
            Some(reporter) => FeedbackItem::locked_for(reporter, report_id).await?,
            None => FeedbackItem::locked(report_id).await?,
        };

        let count = FeedbackAttachment::query()
            .filter(FeedbackAttachment::feedback_item_id.eq(report_id))
            .filter(same_place)
            .count()
            .await?;
        if usize::try_from(count)? >= max_files {
            let count = max_files.to_string();
            invalid!(file => words.fill("form.max_files_reached", &[("count", &count)]));
        }

        file.save(comment_id).await
    })
    .await
}

// A disk can leave the configuration of the application before its files leave the database.
pub fn disk(name: &str) -> laravel::Result<Disk> {
    storage::disk(name).or_else(|error| {
        laravel::report(error);
        laravel::abort!(404)
    })
}

pub async fn delete_attachments(which: Condition) -> laravel::Result<()> {
    let attachments = FeedbackAttachment::query()
        .filter(which.clone())
        .lock_for_update()
        .get()
        .await?;
    FeedbackAttachment::query().filter(which).delete().await?;
    for attachment in attachments {
        delete_after_commit(attachment.disk, attachment.path).await?;
    }

    Ok(())
}

// A disk can't undo a delete, so it waits until the change is saved.
pub async fn delete_after_commit(disk: String, path: String) -> laravel::Result<()> {
    db::after_commit(async move || {
        if let Err(error) = delete(&disk, &path).await {
            laravel::report(error);
        }

        Ok(())
    })
    .await
}

async fn delete(disk: &str, path: &str) -> laravel::Result<()> {
    storage::disk(disk)?.delete(path).await
}

// The extension stays, because it tells whether the file is a picture.
fn shortened(name: &str) -> String {
    let length = name.chars().count();
    if length <= MAX_NAME {
        return name.to_owned();
    }

    let extension = name.rfind('.').map_or("", |dot| &name[dot..]);
    let extension: String = extension.chars().take(MAX_EXTENSION).collect();
    let stem = name.chars().take(MAX_NAME - extension.chars().count());

    stem.collect::<String>() + &extension
}

#[cfg(test)]
pub mod testing {
    use laravel::axum::body::Body;
    use laravel::axum::extract;
    use laravel::prelude::*;

    use super::*;

    #[laravel::input]
    #[validate(anyone)]
    struct Form {
        #[validate(required)]
        file: UploadedFile,
    }

    // As it arrives from a browser.
    pub async fn upload(picture: &[u8]) -> laravel::Result<Upload> {
        let head =
            b"--x\r\nContent-Disposition: form-data; name=\"file\"; filename=\"a.png\"\r\n\r\n";
        let request = extract::Request::builder()
            .method("POST")
            .header("content-type", "multipart/form-data; boundary=x")
            .body(Body::from([head, picture, b"\r\n--x--\r\n"].concat()))?;
        let mut request = Request::from_http(request);
        request.load_input().await?;
        let form: Form = request.validate().await?;

        Ok(Upload::of_type(form.file, &["png"]).await?.unwrap())
    }
}

#[cfg(test)]
mod tests {
    use std::future;
    use std::time::Duration;

    use laravel::stream::TryStreamExt;
    use tokio::time::{sleep, timeout};

    use super::testing::upload;
    use super::*;
    use crate::factories::reporter;
    use crate::support::create;
    use crate::support::pictures::PNG;

    #[test]
    fn a_long_name_keeps_its_extension() {
        for (name, expected) in [
            ("photo.png".to_owned(), "photo.png".to_owned()),
            (
                format!("{}.png", "a".repeat(251)),
                format!("{}.png", "a".repeat(251)),
            ),
            (
                format!("{}.png", "ص".repeat(300)),
                format!("{}.png", "ص".repeat(251)),
            ),
            ("a".repeat(300), "a".repeat(255)),
            (
                format!("a.{}", "b".repeat(300)),
                format!("a.{}.{}", "b".repeat(233), "b".repeat(19)),
            ),
        ] {
            assert_eq!(shortened(&name), expected);
        }
    }

    #[laravel::test(app = create)]
    async fn an_upload_that_is_cut_off_leaves_nothing() -> laravel::Result<()> {
        let disk = storage::fake("local")?;
        let lena = reporter().await?;
        let report = laravel::model::create!(FeedbackItem::factory() {
            reporter_type: Some(&lena.kind),
            reporter_id: Some(&lena.id),
        })
        .await?;
        let words = laravel::resolve::<crate::texts::Texts>().await?.current();
        let files = async || disk.all_files("").try_collect::<Vec<_>>().await;

        let adding = add(report.id, None, Some(lena), upload(PNG).await?, words);
        assert!(timeout(Duration::ZERO, adding).await.is_err());

        let stored = store_with(report.id, upload(PNG).await?, async |_| {
            future::pending::<laravel::Result<()>>().await
        });
        assert!(timeout(Duration::from_millis(200), stored).await.is_err());
        assert_ne!(files().await?.len(), 0);

        sleep(Duration::from_millis(1500)).await;
        let deleted = async {
            while !files().await.unwrap().is_empty() {
                sleep(Duration::from_millis(100)).await;
            }
        };
        timeout(Duration::from_secs(10), deleted).await?;
        assert_eq!(FeedbackAttachment::query().count().await?, 0);
        Ok(())
    }
}
