//! Files on their way to a disk, and back to a browser.

mod kind;
mod metadata;

use laravel::db;
use laravel::http::UploadedFile;
use laravel::model::create;
use laravel::validation::invalid;
use laravel::{storage, str, task};

use crate::models::{FeedbackAttachment, FeedbackItem};
use crate::settings::Settings;
use crate::texts::Words;
pub use kind::{IMAGES, is_image};

/// The most characters in the name of a file, and in its extension.
const MAX_NAME: usize = 255;
const MAX_EXTENSION: usize = 20;

/// An uploaded file of a type and a size that the settings allow.
pub struct Upload {
    file: UploadedFile,
    mime: String,
}

impl Upload {
    pub async fn check(file: UploadedFile, words: &Words) -> laravel::Result<Self> {
        let config = laravel::config();
        let settings = config.section::<Settings>();
        let name = file.client_name();

        let Some(mime) = kind::allowed_type(&file, &settings.extensions()).await? else {
            invalid!(file => words.fill("form.file_type_not_allowed", &[("name", name)]));
        };
        if file.size() > settings.max_bytes() {
            let size = settings.max_megabytes();
            invalid!(file => words.fill("form.file_too_large", &[("name", name), ("size", &size)]));
        }

        Ok(Self { file, mime })
    }

    /// Writes the file under a random name, a picture without its metadata.
    async fn write(&self, report_id: i64) -> laravel::Result<StoredFile> {
        let config = laravel::config();
        let settings = config.section::<Settings>();
        let disk = storage::disk(&settings.disk)?;
        let directory = format!("{}/{report_id}", settings.directory);
        let directory = directory.trim_start_matches('/');

        let clean = if settings.strip_metadata && metadata::is_removable(&self.mime) {
            metadata::remove(&self.file.bytes().await?)
        } else {
            None
        };
        let (path, size) = match clean {
            Some(picture) => {
                let size = u64::try_from(picture.len())?;
                let extension = self.file.extension().unwrap_or_default();
                let path = format!("{directory}/{}.{extension}", str::random(40));
                disk.put(&path, picture).await?;
                (path, size)
            }
            None => (
                disk.put_file(directory, &self.file).await?,
                self.file.size(),
            ),
        };

        Ok(StoredFile {
            disk: settings.disk.clone(),
            path,
            name: shortened(self.file.client_name()),
            mime: self.mime.clone(),
            size: size.try_into()?,
        })
    }
}

/// A file on its disk, which a row still has to name.
struct StoredFile {
    disk: String,
    path: String,
    name: String,
    mime: String,
    size: i64,
}

impl StoredFile {
    /// Deletes the file, unless its row is there after all: a connection can be lost during the
    /// commit.
    async fn discard(&self) -> laravel::Result<()> {
        let is_saved = FeedbackAttachment::query()
            .filter(FeedbackAttachment::path.eq(&self.path))
            .use_write_connection()
            .exists()
            .await?;
        if !is_saved {
            storage::disk(&self.disk)?.delete(&self.path).await?;
        }

        Ok(())
    }
}

/// Adds a file to a report, until the report has as many as it may have.
///
/// The file is written first, because a slow disk would keep the report locked. The work goes on
/// when the browser goes away in the middle of it, which would leave a file without a row.
pub async fn add_to_report(
    report: &FeedbackItem,
    upload: Upload,
    words: Words,
) -> laravel::Result<FeedbackAttachment> {
    let report_id = report.id;

    task::spawn(async move {
        let file = upload.write(report_id).await?;
        let saved = save(report_id, &file, &words).await;
        if saved.is_err()
            && let Err(error) = file.discard().await
        {
            laravel::report(error);
        }

        saved
    })
    .await?
}

async fn save(
    report_id: i64,
    file: &StoredFile,
    words: &Words,
) -> laravel::Result<FeedbackAttachment> {
    let max_files = laravel::config().section::<Settings>().max_files();

    db::transaction(async |_| {
        // Two uploads at once would both count the files before the other one's is there.
        FeedbackItem::query()
            .lock_for_update()
            .find_or_fail(report_id)
            .await?;

        let count = FeedbackAttachment::query()
            .filter(FeedbackAttachment::feedback_item_id.eq(report_id))
            .filter(FeedbackAttachment::feedback_comment_id.is_null())
            .count()
            .await?;
        if usize::try_from(count)? >= max_files {
            let count = max_files.to_string();
            invalid!(file => words.fill("form.max_files_reached", &[("count", &count)]));
        }

        create!(FeedbackAttachment {
            feedback_item_id: report_id,
            disk: &file.disk,
            path: &file.path,
            original_name: &file.name,
            mime: Some(&file.mime),
            size: file.size,
        })
        .await
    })
    .await
}

/// A name that fits its column. It keeps its extension, which tells whether it is a picture.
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
