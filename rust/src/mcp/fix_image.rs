use laravel::cache::LockTimeout;
use laravel::config::Section;
use laravel::http::{StatusCode, UploadedFile};
use laravel::prelude::*;
use laravel::validation::ValidationError;
use serde_json::json;

use crate::actions::prepared_replies::{self, Problem};
use crate::files::Upload;
use crate::models::FeedbackPreparedReply;
use crate::settings::{McpSettings, Settings};

#[laravel::query]
struct Ticket {
    token: Option<String>,
}

#[laravel::input]
#[validate(anyone)]
struct NewImage {
    #[validate(required)]
    image: UploadedFile,
}

// There is no session and no key. The token is the only permission, and nobody learns what is wrong with it.
pub async fn store(
    Params(id): Params<String>,
    settings: Section<Settings>,
    mcp: Section<McpSettings>,
    request: Request,
) -> laravel::Result<Response> {
    let refused = || Ok(StatusCode::NOT_FOUND.into_response());
    let ticket: Ticket = request.query().await?;
    let Some((id, token)) = id.parse::<i64>().ok().zip(ticket.token) else {
        return refused();
    };
    if !mcp.outcomes_on() {
        return refused();
    }
    let Some(reply) = FeedbackPreparedReply::find(id)
        .await?
        .filter(|reply| prepared_replies::takes_image(reply, &token))
    else {
        return refused();
    };

    let input: NewImage = match request.validate().await {
        Ok(input) => input,
        Err(ValidationError::Invalid(invalid)) => {
            let problems = invalid.errors().values().flatten().cloned().collect();
            return Ok(wrong(problems));
        }
        Err(ValidationError::Failed(error)) => return Err(error),
    };
    let extensions = settings.image_extensions();
    let Some(upload) = Upload::of_type(input.image, &extensions).await? else {
        let extensions = extensions.join(", ");
        let problem = format!("The image field must be a file of type: {extensions}.");
        return Ok(wrong(vec![problem]));
    };
    if upload.size() > settings.max_bytes() {
        let most = settings.max_kb;
        let problem = format!("The image field must not be greater than {most} kilobytes.");
        return Ok(wrong(vec![problem]));
    }

    match prepared_replies::add_image(&reply, token, upload).await {
        Ok(()) => Ok(Json(json!({ "stored": true })).into_response()),
        Err(error) if error.is::<Problem>() => refused(),
        Err(error) if error.is::<LockTimeout>() => {
            Ok(StatusCode::SERVICE_UNAVAILABLE.into_response())
        }
        Err(error) => Err(error),
    }
}

fn wrong(problems: Vec<String>) -> Response {
    let answer = Json(json!({ "errors": problems }));

    (StatusCode::UNPROCESSABLE_ENTITY, answer).into_response()
}

#[cfg(test)]
mod tests {
    use laravel::Application;
    use laravel::cache;
    use laravel::http::client::Attachment;
    use laravel::model::update;
    use laravel::storage::{self, Disk};
    use laravel::stream::TryStreamExt;
    use laravel::testing::TestResponse;
    use laravel::testing::prelude::*;

    use super::*;
    use crate::factories::developer;
    use crate::files::testing;
    use crate::mcp::testing::with_send;
    use crate::models::{FeedbackAttachment, FeedbackItem, PreparedReplyState, ReplyImage, Via};
    use crate::support::pictures::{JPEG, PNG};
    use crate::support::with_agents;

    async fn reply() -> laravel::Result<FeedbackPreparedReply> {
        let report = FeedbackItem::factory().create().await?;

        FeedbackPreparedReply::factory().on(&report).create().await
    }

    async fn upload(app: &Application, address: String, file: &'static [u8]) -> TestResponse {
        app.post(format!("/feedback-board/mcp/fix-image/{address}"))
            .attach("image", Attachment::from_data(file, "../secret.png"))
            .await
    }

    async fn files(disk: &Disk) -> laravel::Result<usize> {
        Ok(disk.all_files("").try_collect::<Vec<_>>().await?.len())
    }

    fn refused(answer: &TestResponse) {
        answer.assert_not_found();
        assert_eq!(answer.text(), "");
    }

    #[laravel::test(app = with_send)]
    async fn a_link_stores_one_image(app: Application) -> laravel::Result<()> {
        let disk = storage::fake("local")?;
        let reply = reply().await?;
        let token = prepared_replies::ask_for_image(&reply).await?;
        let link = format!("{}?token={token}", reply.id);

        upload(&app, link.clone(), PNG)
            .await
            .assert_ok()
            .assert_exact_json(json!({ "stored": true }));
        refused(&upload(&app, link, PNG).await);

        let first = reply.fresh().await?.unwrap().image;
        let path = first.path.clone().unwrap();
        assert!(path.starts_with(&format!("feedback-board/{}/", reply.feedback_item_id)));
        assert_eq!(disk.get(&path).await?, PNG);
        assert_eq!(first.name.as_deref(), Some("after.png"));
        assert_eq!(FeedbackAttachment::query().count().await?, 0);

        let token = prepared_replies::ask_for_image(&reply).await?;
        upload(&app, format!("{}?token={token}", reply.id), JPEG)
            .await
            .assert_ok();

        let second = reply.fresh().await?.unwrap().image;
        assert_eq!(second.name.as_deref(), Some("after.jpg"));
        assert_eq!(second.mime.as_deref(), Some("image/jpeg"));
        assert!(disk.missing(&path).await?);
        assert!(disk.exists(second.path.as_deref().unwrap()).await?);
        Ok(())
    }

    #[laravel::test(app = with_send)]
    async fn nobody_learns_what_is_wrong_with_a_link(app: Application) -> laravel::Result<()> {
        app.freeze_time();
        let disk = storage::fake("local")?;
        let reply = reply().await?;
        let replaced = prepared_replies::ask_for_image(&reply).await?;
        let token = prepared_replies::ask_for_image(&reply).await?;
        let id = reply.id;

        for link in [
            id.to_string(),
            format!("{id}?token="),
            format!("{id}?token={replaced}"),
            format!("{id}?token[]={token}"),
            format!("{}?token={token}", id + 1),
            format!("one?token={token}"),
        ] {
            refused(&upload(&app, link, PNG).await);
        }

        app.travel(10.minutes());
        refused(&upload(&app, format!("{id}?token={token}"), PNG).await);
        assert_eq!(files(&disk).await?, 0);
        Ok(())
    }

    #[laravel::test(app = with_send)]
    async fn only_a_draft_takes_an_image(app: Application) -> laravel::Result<()> {
        storage::fake("local")?;
        let omar = developer().await?;

        for state in [
            PreparedReplyState::Approved,
            PreparedReplyState::Sent,
            PreparedReplyState::Discarded,
        ] {
            let mut reply = reply().await?;
            let token = prepared_replies::ask_for_image(&reply).await?;
            update!(reply { state }).await?;

            refused(&upload(&app, format!("{}?token={token}", reply.id), PNG).await);
        }

        let reply = reply().await?;
        let token = prepared_replies::ask_for_image(&reply).await?;
        let seen = reply.fingerprint();
        prepared_replies::approve(&reply, &omar, Via::Board, &seen).await?;
        refused(&upload(&app, format!("{}?token={token}", reply.id), PNG).await);
        Ok(())
    }

    fn without_outcomes() -> Application {
        with_agents("off").create()
    }

    #[laravel::test(app = without_outcomes)]
    async fn the_application_may_take_the_links_back(app: Application) -> laravel::Result<()> {
        storage::fake("local")?;
        let reply = reply().await?;
        let token = prepared_replies::ask_for_image(&reply).await?;

        refused(&upload(&app, format!("{}?token={token}", reply.id), PNG).await);
        Ok(())
    }

    #[laravel::test(app = with_send)]
    async fn a_link_works_until_the_image_is_right(app: Application) -> laravel::Result<()> {
        let disk = storage::fake("local")?;
        let reply = reply().await?;
        let token = prepared_replies::ask_for_image(&reply).await?;
        let link = format!("{}?token={token}", reply.id);

        upload(&app, link.clone(), b"<svg></svg>")
            .await
            .assert_status(422);
        assert_eq!(files(&disk).await?, 0);
        assert_eq!(reply.fresh().await?.unwrap().image, ReplyImage::default());

        upload(&app, link, PNG).await.assert_ok();
        Ok(())
    }

    #[laravel::test(app = with_send)]
    async fn a_disk_that_fails_keeps_the_new_image(app: Application) -> laravel::Result<()> {
        storage::fake("local")?;
        let mut reply = reply().await?;
        update!(reply {
            image: ReplyImage {
                disk: Some("no-such-disk".to_owned()),
                path: Some("old.png".to_owned()),
                ..reply.image.clone()
            }
        })
        .await?;
        let token = prepared_replies::ask_for_image(&reply).await?;

        upload(&app, format!("{}?token={token}", reply.id), PNG)
            .await
            .assert_ok();

        let image = reply.fresh().await?.unwrap().image;
        assert_eq!(image.disk.as_deref(), Some("local"));
        Ok(())
    }

    #[laravel::test(app = with_send)]
    async fn an_image_waits_while_somebody_acts_on_the_reply(
        app: Application,
    ) -> laravel::Result<()> {
        storage::fake("local")?;
        let reply = reply().await?;
        let token = prepared_replies::ask_for_image(&reply).await?;
        let name = format!("feedback-board:prepared:{}", reply.feedback_item_id);
        let somebody = cache::lock(&name, 1.minute())?;
        assert!(somebody.acquire().await?);
        let link = format!("{}?token={token}", reply.id);

        let busy = upload(&app, link.clone(), PNG).await;
        busy.assert_status(503);
        assert_eq!(busy.text(), "");

        somebody.release().await?;
        upload(&app, link, PNG).await.assert_ok();
        Ok(())
    }

    #[laravel::test(app = with_send)]
    async fn a_token_cant_be_guessed(app: Application) -> laravel::Result<()> {
        app.freeze_time();
        for _ in 0..10 {
            refused(&upload(&app, "1?token=a".to_owned(), PNG).await);
        }

        upload(&app, "1?token=a".to_owned(), PNG)
            .await
            .assert_status(429);
        Ok(())
    }

    #[laravel::test(app = with_send)]
    async fn a_reply_that_was_approved_meanwhile_takes_no_image() -> laravel::Result<()> {
        let disk = storage::fake("local")?;
        let mut reply = reply().await?;
        let token = prepared_replies::ask_for_image(&reply).await?;
        let seen = reply.fresh().await?.unwrap();
        update!(reply {
            state: PreparedReplyState::Approved
        })
        .await?;

        let refused = prepared_replies::add_image(&seen, token, testing::upload(PNG).await?).await;

        assert!(refused.unwrap_err().is::<Problem>());
        assert_eq!(reply.fresh().await?.unwrap().image.path, None);
        assert_eq!(files(&disk).await?, 0);
        Ok(())
    }
}
