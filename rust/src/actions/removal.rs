use laravel::db::{self, Condition, col, values};
use serde_json::Value;

use crate::files;
use crate::models::{
    AuthorRole, FeedbackActivity, FeedbackAttachment, FeedbackComment, FeedbackItem,
    FeedbackPreparedReply,
};
use crate::settings::Settings;

const REPORTS_AT_ONCE: u64 = 100;

/// Removes a user from the reports they sent, also after their account is gone, and returns how
/// many reports that were.
///
/// Their name, address and ID, the page they were on, and the files they attached are deleted. The
/// reports stay for the developers, with what others wrote.
///
/// A new report that the user is sending at that moment can still arrive after the call. To be
/// certain, call it once more a minute later.
///
/// ```no_run
/// # async fn delete_account(user_id: i64) -> laravel::Result<()> {
/// feedback_board::forget_reporter(user_id).await?;
/// # Ok(())
/// # }
/// ```
pub async fn forget_reporter(user_id: impl ToString + Send) -> laravel::Result<usize> {
    let kind = laravel::config().section::<Settings>().user_type.clone();
    let id = user_id.to_string();

    db::transaction(async |_| {
        let mut count = 0;
        loop {
            let reports = FeedbackItem::query()
                .filter(sent_by(&kind, &id))
                .order_by(FeedbackItem::id)
                .limit(REPORTS_AT_ONCE)
                .lock_for_update()
                .get()
                .await?;
            if reports.is_empty() {
                return Ok(count);
            }

            count += reports.len();
            for report in reports {
                strip(report, &kind, &id).await?;
            }
        }
    })
    .await
}

pub async fn count_reports_of(user_id: &str) -> laravel::Result<u64> {
    let config = laravel::config();
    let kind = &config.section::<Settings>().user_type;

    FeedbackItem::query()
        .filter(sent_by(kind, user_id))
        .count()
        .await
}

fn sent_by(kind: &str, id: &str) -> Condition {
    FeedbackItem::reporter_type.eq(kind) & FeedbackItem::reporter_id.eq(id)
}

// Straight to the tables: forgetting someone is no change of a report, so its times stay.
async fn strip(report: FeedbackItem, kind: &str, id: &str) -> laravel::Result<()> {
    let theirs: Vec<i64> = FeedbackComment::query()
        .filter(FeedbackComment::feedback_item_id.eq(report.id))
        .filter(FeedbackComment::author_role.eq(AuthorRole::Reporter))
        .lock_for_update()
        .pluck(FeedbackComment::id)
        .await?;

    delete_files(
        FeedbackAttachment::feedback_item_id.eq(report.id)
            & (FeedbackAttachment::feedback_comment_id.is_null()
                | FeedbackAttachment::feedback_comment_id.is_in(theirs.clone())),
    )
    .await?;

    let nobody = None::<String>;
    db::table("feedback_comments")
        .filter(col("id").is_in(theirs))
        .update(values! { author_type: &nobody, author_id: &nobody })
        .await?;
    db::table("feedback_activities")
        .filter(FeedbackActivity::feedback_item_id.eq(report.id))
        .filter(FeedbackActivity::actor_type.eq(kind))
        .filter(FeedbackActivity::actor_id.eq(id))
        .update(values! { actor_type: &nobody, actor_id: &nobody })
        .await?;
    db::table("feedback_items")
        .filter(col("id").eq(report.id))
        .update(values! {
            reporter_type: &nobody,
            reporter_id: &nobody,
            reporter_name: &nobody,
            reporter_email: &nobody,
            meta: report.meta.map(without_the_person),
        })
        .await?;

    Ok(())
}

// What the browser told about the person. The code behind the page stays.
fn without_the_person(mut meta: Value) -> Value {
    for (place, name) in [
        ("", "url"),
        ("", "user_agent"),
        ("/context", "errors"),
        ("/context/page", "path"),
    ] {
        if let Some(Value::Object(values)) = meta.pointer_mut(place) {
            values.remove(name);
        }
    }

    meta
}

/// Deletes a report with its conversation and files, and returns whether it was there.
///
/// ```no_run
/// # async fn delete(report_id: i64) -> laravel::Result<()> {
/// feedback_board::delete_report(report_id).await?;
/// # Ok(())
/// # }
/// ```
pub async fn delete_report(report_id: i64) -> laravel::Result<bool> {
    db::transaction(async |_| {
        let Some(report) = FeedbackItem::query()
            .lock_for_update()
            .find(report_id)
            .await?
        else {
            return Ok(false);
        };

        let pictures = FeedbackPreparedReply::query()
            .filter(FeedbackPreparedReply::feedback_item_id.eq(report_id))
            .lock_for_update()
            .get()
            .await?
            .into_iter()
            .filter_map(|reply| reply.image.disk.zip(reply.image.path));
        for (disk, path) in pictures {
            files::delete_after_commit(disk, path).await?;
        }
        delete_files(FeedbackAttachment::feedback_item_id.eq(report_id)).await?;
        // The database deletes what belongs to it.
        report.delete().await?;

        Ok(true)
    })
    .await
}

async fn delete_files(which: Condition) -> laravel::Result<()> {
    let attachments = FeedbackAttachment::query()
        .filter(which.clone())
        .lock_for_update()
        .get()
        .await?;
    FeedbackAttachment::query().filter(which).delete().await?;
    for attachment in attachments {
        files::delete_after_commit(attachment.disk, attachment.path).await?;
    }

    Ok(())
}

#[cfg(test)]
mod tests {
    use std::sync::{Arc, Mutex};

    use laravel::db::Driver;
    use laravel::model::{create, update};
    use laravel::storage;
    use laravel::testing::prelude::*;

    use super::*;
    use crate::current_user::CurrentUser;
    use crate::factories::{developer, reporter};
    use crate::models::Via;
    use crate::support::{User, create};

    async fn sent_by(person: &CurrentUser) -> laravel::Result<FeedbackItem> {
        create!(FeedbackItem::factory() {
            reporter_type: Some(&person.kind),
            reporter_id: Some(&person.id),
            reporter_name: Some(&person.person.name),
            reporter_email: person.person.email.clone(),
        })
        .await
    }

    async fn is_unchanged(report: &FeedbackItem) -> laravel::Result<bool> {
        let now = report.fresh().await?.unwrap();

        Ok(serde_json::to_value(&now)? == serde_json::to_value(report)?)
    }

    #[laravel::test(app = create)]
    async fn a_forgotten_reporter_leaves_the_report(app: Application) -> laravel::Result<()> {
        let [lena, omar, sara] = [reporter().await?, developer().await?, reporter().await?];
        let mut report = sent_by(&lena).await?;
        update!(report {
            meta: Some(json!({
                "url": "https://app.test/orders/7",
                "user_agent": "Firefox",
                "locale": "ar",
                "context": {
                    "errors": [{ "message": "Lena's order" }],
                    "page": { "path": "/orders/7", "route": "orders.show" },
                },
            })),
            assignee_type: Some(&omar.kind),
            assignee_id: Some(&omar.id),
        })
        .await?;
        let report = report.fresh().await?.unwrap();
        let other = sent_by(&sara).await?.fresh().await?.unwrap();
        let theirs = FeedbackComment::factory()
            .on(&report)
            .by(&lena)
            .state(|comment, _| comment.author_role(AuthorRole::Reporter))
            .create()
            .await?;
        let answer = FeedbackComment::factory()
            .on(&report)
            .by(&omar)
            .state(|comment, _| comment.author_role(AuthorRole::Developer))
            .create()
            .await?;
        let disk = storage::fake("local")?;
        for (path, on, comment) in [
            ("report.png", &report, None),
            ("theirs.png", &report, Some(theirs.id)),
            ("answer.png", &report, Some(answer.id)),
            ("other.png", &other, None),
        ] {
            disk.put(path, "a picture").await?;
            create!(FeedbackAttachment::factory().on(on) { path, feedback_comment_id: comment })
                .await?;
        }
        for person in [&lena, &omar] {
            create!(FeedbackActivity::factory().on(&report) {
                actor_type: Some(&person.kind),
                actor_id: Some(&person.id),
            })
            .await?;
        }
        app.travel(3.days());

        assert_eq!(forget_reporter(&lena.id).await?, 1);

        let now = report.fresh().await?.unwrap();
        let mut expected = report.clone();
        expected.reporter_type = None;
        expected.reporter_id = None;
        expected.reporter_name = None;
        expected.reporter_email = None;
        expected.meta = Some(json!({
            "locale": "ar",
            "context": { "page": { "route": "orders.show" } },
        }));
        assert_eq!(
            serde_json::to_value(&now)?,
            serde_json::to_value(&expected)?
        );
        let comment = theirs.fresh().await?.unwrap();
        assert_eq!(comment.author(), (None, None));
        assert_eq!(comment.body, theirs.body);
        assert_eq!(comment.updated_at, theirs.updated_at);
        assert_eq!(answer.fresh().await?.unwrap().author(), answer.author());
        let actors: Vec<Option<String>> = FeedbackActivity::query()
            .order_by(FeedbackActivity::id)
            .pluck(FeedbackActivity::actor_id)
            .await?;
        assert_eq!(actors, [None, Some(omar.id)]);
        for (path, is_there) in [
            ("report.png", false),
            ("theirs.png", false),
            ("answer.png", true),
            ("other.png", true),
        ] {
            assert_eq!(disk.exists(path).await?, is_there, "{path}");
        }
        assert_eq!(FeedbackAttachment::query().count().await?, 2);
        assert!(is_unchanged(&other).await?);
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn every_report_of_a_deleted_user_is_stripped() -> laravel::Result<()> {
        let user = User::factory().create().await?;
        let lena = CurrentUser::from(&user);
        let (kind, id) = (lena.kind, lena.id);
        FeedbackItem::factory()
            .state(move |report, _| report.reporter_type(Some(&kind)).reporter_id(Some(&id)))
            .count(205)
            .create()
            .await?;
        let id = user.id;
        user.delete().await?;

        assert_eq!(forget_reporter(id).await?, 205);

        assert_eq!(forget_reporter(id).await?, 0);
        assert_eq!(FeedbackItem::query().count().await?, 205);
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn a_deleted_report_takes_its_files_with_it() -> laravel::Result<()> {
        let [lena, omar] = [reporter().await?, developer().await?];
        let [report, other] = [sent_by(&lena).await?, sent_by(&lena).await?];
        let comment = FeedbackComment::factory().on(&report).create().await?;
        let disk = storage::fake("local")?;
        for (path, on, comment) in [
            ("report.png", &report, None),
            ("answer.png", &report, Some(comment.id)),
            ("other.png", &other, None),
        ] {
            disk.put(path, "a picture").await?;
            create!(FeedbackAttachment::factory().on(on) { path, feedback_comment_id: comment })
                .await?;
        }
        disk.put("after.png", "a picture").await?;
        FeedbackPreparedReply::factory()
            .on(&report)
            .approved_by(&omar, Via::Board)
            .with_image("after.png")
            .create()
            .await?;

        assert!(delete_report(report.id).await?);

        assert!(!delete_report(report.id).await?);
        for (path, is_there) in [
            ("report.png", false),
            ("answer.png", false),
            ("after.png", false),
            ("other.png", true),
        ] {
            assert_eq!(disk.exists(path).await?, is_there, "{path}");
        }
        assert_eq!(FeedbackItem::query().count().await?, 1);
        assert_eq!(FeedbackComment::query().count().await?, 0);
        assert_eq!(FeedbackAttachment::query().count().await?, 1);
        assert_eq!(FeedbackPreparedReply::query().count().await?, 0);
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn the_files_stay_when_the_change_is_undone() -> laravel::Result<()> {
        let lena = reporter().await?;
        let report = sent_by(&lena).await?;
        let disk = storage::fake("local")?;
        disk.put("report.png", "a picture").await?;
        create!(FeedbackAttachment::factory().on(&report) { path: "report.png" }).await?;

        for forgets in [true, false] {
            let undone: laravel::Result<()> = db::transaction(async |_| {
                if forgets {
                    forget_reporter(&lena.id).await?;
                } else {
                    delete_report(report.id).await?;
                }
                Err(laravel::Error::msg("undone"))
            })
            .await;

            assert!(undone.is_err());
            assert!(is_unchanged(&report.fresh().await?.unwrap()).await?);
            assert!(disk.exists("report.png").await?);
            assert_eq!(FeedbackAttachment::query().count().await?, 1);
        }
        Ok(())
    }

    // On MySQL, a plain read in a transaction can be older than the lock on the report.
    #[laravel::test(app = create)]
    async fn what_is_deleted_is_read_with_a_lock() -> laravel::Result<()> {
        let connection = db::default_connection()?;
        if connection.driver() == Driver::Sqlite {
            return Ok(());
        }
        let lena = reporter().await?;
        let report = sent_by(&lena).await?;
        let reads: Arc<Mutex<Vec<String>>> = Arc::default();
        db::listen({
            let reads = Arc::clone(&reads);
            move |query| {
                if query.sql.starts_with("select") && query.sql.contains("feedback_") {
                    reads.lock().unwrap().push(query.sql.to_string());
                }
            }
        });

        forget_reporter(&lena.id).await?;
        delete_report(report.id).await?;

        let reads = reads.lock().unwrap();
        assert_eq!(reads.len(), 7);
        for read in reads.iter() {
            assert!(read.ends_with("for update"), "{read}");
        }
        Ok(())
    }
}
