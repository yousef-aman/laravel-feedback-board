use laravel::db;
use laravel::http::{HeaderMap, UploadedFile};
use laravel::validation::invalid;

use super::once::{self, Purpose};
use crate::actions::comments;
use crate::current_user::CurrentUser;
use crate::files::{self, StoredFile, Upload};
use crate::models::{AuthorRole, TextFormat};
use crate::settings::Settings;
use crate::texts::Words;

pub struct NewComment {
    pub report_id: i64,
    pub role: AuthorRole,
    pub is_internal: bool,
    pub body: Option<String>,
    pub format: Option<TextFormat>,
    pub file: Option<UploadedFile>,
    pub key: Option<String>,
}

impl NewComment {
    // Once for an `Idempotency-Key`, and never without its image.
    pub async fn save(
        self,
        headers: &HeaderMap,
        author: &CurrentUser,
        words: &Words,
    ) -> laravel::Result<i64> {
        let Self {
            report_id,
            role,
            is_internal,
            body,
            format,
            file,
            key,
        } = self;
        let image = match file {
            Some(file) => {
                let allowed = laravel::config().section::<Settings>().image_extensions();
                Some(Upload::check(file, &allowed, words).await?.with_key(key))
            }
            None if body.is_none() => invalid!(body => words.get("composer.empty")),
            None => None,
        };
        let purpose = match role {
            AuthorRole::Reporter => Purpose::Reply(report_id),
            AuthorRole::Developer | AuthorRole::Ai => Purpose::Comment(report_id),
        };

        let by = author.clone();
        once::create(headers, author, purpose, async move |once| {
            let save = async |image: Option<&StoredFile>| {
                let comment = comments::add(comments::NewComment {
                    report_id,
                    author: &by,
                    role,
                    body: body.as_deref().unwrap_or_default(),
                    format: format.unwrap_or_default(),
                    is_internal,
                })
                .await?;
                if let Some(image) = image {
                    image.save(Some(comment.id)).await?;
                }

                once.remember(comment.id).await
            };

            match image {
                Some(image) => {
                    files::store_with(report_id, image, async |file| save(Some(file)).await).await
                }
                None => db::transaction(async |_| save(None).await).await,
            }
        })
        .await
    }
}
