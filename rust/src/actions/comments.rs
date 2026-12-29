use laravel::db;
use laravel::model::{create, update};
use serde_json::json;

use crate::current_user::CurrentUser;
use crate::events::FeedbackReplied;
use crate::models::{
    ActivityAction, AuthorRole, FeedbackActivity, FeedbackComment, FeedbackItem, TextFormat,
};

pub struct NewComment<'a> {
    pub report_id: i64,
    pub author: &'a CurrentUser,
    pub role: AuthorRole,
    pub body: &'a str,
    pub format: TextFormat,
    pub is_internal: bool,
}

pub async fn add(new: NewComment<'_>) -> laravel::Result<FeedbackComment> {
    save(new, false).await
}

// For a comment that comes with another change, whose event tells about both.
pub async fn add_quietly(new: NewComment<'_>) -> laravel::Result<FeedbackComment> {
    save(new, true).await
}

async fn save(new: NewComment<'_>, is_quiet: bool) -> laravel::Result<FeedbackComment> {
    let NewComment {
        report_id,
        author,
        role,
        body,
        format,
        is_internal,
    } = new;

    db::transaction(async |_| {
        // On MySQL a new comment shares a lock on its report. Two replies that write the report
        // only after that would wait for each other forever.
        let mut report = match role {
            AuthorRole::Reporter => FeedbackItem::locked_for(author, report_id).await?,
            AuthorRole::Developer | AuthorRole::Ai => FeedbackItem::locked(report_id).await?,
        };
        if !is_internal {
            update!(report {
                reporter_activity_at: laravel::now()
            })
            .await?;
        }

        let comment = create!(FeedbackComment {
            feedback_item_id: report_id,
            author_type: Some(&author.kind),
            author_id: Some(&author.id),
            author_role: role,
            body,
            body_format: format.stored(),
            is_internal,
        })
        .await?;
        create!(FeedbackActivity {
            feedback_item_id: report_id,
            actor_type: Some(&author.kind),
            actor_id: Some(&author.id),
            action: ActivityAction::Replied,
            properties: Some(json!({ "is_internal": is_internal })),
        })
        .await?;

        FeedbackReplied {
            report_id,
            comment_id: comment.id,
            is_internal,
            is_quiet,
        }
        .dispatch()
        .await?;

        Ok(comment)
    })
    .await
}

#[cfg(test)]
mod tests {
    use std::sync::{Arc, Mutex};

    use laravel::{Application, db, event};

    use super::*;
    use crate::events::FeedbackReplied;
    use crate::factories::{developer, reporter};
    use crate::models::{ActivityAction, FeedbackActivity, FeedbackItem};
    use crate::support::create;

    fn reply<'a>(report: &FeedbackItem, author: &'a CurrentUser) -> NewComment<'a> {
        NewComment {
            report_id: report.id,
            author,
            role: AuthorRole::Developer,
            body: "Fixed in build 12",
            format: TextFormat::Plain,
            is_internal: false,
        }
    }

    #[laravel::test(app = create)]
    async fn a_reply_is_saved_logged_and_told(app: Application) -> laravel::Result<()> {
        app.freeze_second();
        let report = FeedbackItem::factory().create().await?;
        let omar = developer().await?;
        let events = event::fake();

        let comment = add(reply(&report, &omar)).await?.fresh().await?.unwrap();

        assert_eq!(comment.feedback_item_id, report.id);
        assert_eq!(comment.author_type.as_deref(), Some("user"));
        assert_eq!(comment.author_id.as_ref(), Some(&omar.id));
        assert_eq!(comment.author_role, AuthorRole::Developer);
        assert_eq!(comment.body, "Fixed in build 12");
        assert!(!comment.is_internal);
        assert_eq!(
            report.fresh().await?.unwrap().reporter_activity_at,
            Some(laravel::now().timestamp())
        );

        let history = FeedbackActivity::all().await?;
        assert_eq!(history.len(), 1);
        assert_eq!(history[0].feedback_item_id, report.id);
        assert_eq!(history[0].action, ActivityAction::Replied);
        assert_eq!(history[0].actor_type.as_deref(), Some("user"));
        assert_eq!(history[0].actor_id.as_ref(), Some(&omar.id));
        assert_eq!(history[0].properties, Some(json!({ "is_internal": false })));

        events.assert_dispatched_times::<FeedbackReplied>(1);
        events.assert_dispatched_where::<FeedbackReplied>(|event| {
            event.report_id == report.id
                && event.comment_id == comment.id
                && !event.is_internal
                && !event.is_quiet
        });
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn a_note_is_nothing_new_for_the_reporter() -> laravel::Result<()> {
        let report = FeedbackItem::factory().create().await?;
        let omar = developer().await?;
        let events = event::fake();

        let note = add(NewComment {
            role: AuthorRole::Ai,
            is_internal: true,
            ..reply(&report, &omar)
        })
        .await?;

        assert!(note.is_internal);
        assert_eq!(note.author_role, AuthorRole::Ai);
        assert_eq!(report.fresh().await?.unwrap().reporter_activity_at, None);
        assert_eq!(
            FeedbackActivity::all().await?[0].properties,
            Some(json!({ "is_internal": true }))
        );
        events.assert_dispatched_where::<FeedbackReplied>(|event| event.is_internal);
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn a_reply_that_a_change_of_status_tells_about_is_quiet() -> laravel::Result<()> {
        let report = FeedbackItem::factory().create().await?;
        let events = event::fake();

        add_quietly(reply(&report, &developer().await?)).await?;

        events.assert_dispatched_where::<FeedbackReplied>(|event| event.is_quiet);
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn the_report_is_written_before_the_comment() -> laravel::Result<()> {
        let report = FeedbackItem::factory().create().await?;
        let omar = developer().await?;
        let written: Arc<Mutex<Vec<String>>> = Arc::default();
        db::listen({
            let written = Arc::clone(&written);
            move |query| {
                let sql = query.sql.replace(['"', '`'], "");
                if let Some(table) = ["update ", "insert into "]
                    .iter()
                    .find_map(|write| sql.strip_prefix(write))
                {
                    let table = table.split(' ').next().unwrap_or_default();
                    written.lock().unwrap().push(table.to_owned());
                }
            }
        });

        add(reply(&report, &omar)).await?;

        assert_eq!(
            *written.lock().unwrap(),
            ["feedback_items", "feedback_comments", "feedback_activities"]
        );
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn a_report_that_is_gone_gets_no_comment() -> laravel::Result<()> {
        let mut report = FeedbackItem::factory().create().await?;
        report.id += 1;
        let lena = reporter().await?;

        for is_internal in [false, true] {
            let refused = add(NewComment {
                is_internal,
                ..reply(&report, &lena)
            })
            .await;

            assert_eq!(refused.unwrap_err().status(), 404);
        }
        assert_eq!(FeedbackComment::query().count().await?, 0);
        assert_eq!(FeedbackActivity::query().count().await?, 0);
        Ok(())
    }
}
