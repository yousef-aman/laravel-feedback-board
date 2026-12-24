mod kind;
mod metadata;

use laravel::db;
use laravel::http::UploadedFile;
use laravel::model::create;
use laravel::validation::invalid;
use laravel::{storage, str, task};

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

        Ok(kind.map(|kind| Self { file, kind }))
    }

    pub fn size(&self) -> u64 {
        self.file.size()
    }

    async fn write(&self, report_id: i64) -> laravel::Result<StoredFile> {
        let config = laravel::config();
        let settings = config.section::<Settings>();
        let disk = storage::disk(&settings.disk)?;
        let directory = format!("{}/{report_id}", settings.directory);
        let directory = directory.trim_start_matches('/');

        let clean = if settings.strip_metadata && metadata::is_removable(&self.kind.mime) {
            metadata::remove(&self.file.bytes().await?)
        } else {
            None
        };
        let name = format!("{}.{}", str::random(40), self.kind.extension);
        let (path, size) = match clean {
            Some(picture) => {
                let size = u64::try_from(picture.len())?;
                let path = format!("{directory}/{name}");
                disk.put(&path, picture).await?;
                (path, size)
            }
            None => (
                disk.put_file_as(directory, &self.file, &name).await?,
                self.file.size(),
            ),
        };

        Ok(StoredFile {
            report_id,
            disk: settings.disk.clone(),
            path,
            name: shortened(self.file.client_name()),
            mime: self.kind.mime.clone(),
            size: size.try_into()?,
        })
    }
}

pub struct StoredFile {
    report_id: i64,
    pub disk: String,
    pub path: String,
    name: String,
    pub mime: String,
    pub size: i64,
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

pub async fn store_with<T>(
    report_id: i64,
    upload: Upload,
    save: impl AsyncFnOnce(&StoredFile) -> laravel::Result<T>,
) -> laravel::Result<T> {
    // The file is written first, because a slow disk would keep the report locked.
    let file = upload.write(report_id).await?;
    let saved = db::transaction(async |_| save(&file).await).await;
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

    // A browser that goes away in the middle would leave a file without a row.
    task::spawn(async move {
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
    })
    .await?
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
mod tests {
    use super::*;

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
}
