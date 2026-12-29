use std::cmp::Reverse;
use std::collections::HashSet;

use laravel::db::{self, col};
use laravel::time::Timestamp;
use laravel::time::civil::Date;
use serde_json::{Value, json};

use super::{cover, numbers, plan};
use crate::actions::places;
use crate::current_user::CurrentUser;
use crate::documents::attachment::attachment;
use crate::models::{
    FeedbackAttachment, FeedbackChecklist, FeedbackComment, FeedbackItem, FeedbackMember,
    FeedbackPreparedReply, FeedbackRead, FeedbackTask, Priority, ReportType, ReporterAnswer,
    Status,
};
use crate::names::Names;
use crate::person;
use crate::settings::McpSettings;
use crate::time::iso;

// Not the whole report, because the board has every report there is.
#[derive(db::FromRow)]
pub struct Card {
    pub id: i64,
    r#type: ReportType,
    title: String,
    pub status: Status,
    priority: Option<Priority>,
    pub created_at: Timestamp,
    pub resolved_at: Option<Timestamp>,
    reporter_type: Option<String>,
    reporter_id: Option<String>,
    reporter_name: Option<String>,
    reporter_email: Option<String>,
    pub reporter_answer: Option<ReporterAnswer>,
    assignee_type: Option<String>,
    assignee_id: Option<String>,
    board_position: Option<i64>,
    due_on: Option<Date>,
    // When the developer opened it.
    read_at: Option<Timestamp>,
    replies: i64,
    internal: i64,
    unread: i64,
    attachments: i64,
    tasks: i64,
    done_tasks: i64,
}

impl Card {
    fn is_new_to(&self, developer: &CurrentUser, start: Timestamp) -> bool {
        let is_own = self.reporter_type.as_ref() == Some(&developer.kind)
            && self.reporter_id.as_ref() == Some(&developer.id);

        self.read_at.is_none() && self.status.is_open() && self.created_at > start && !is_own
    }
}

// The newest report is first, except where a developer has put a card somewhere else.
pub async fn board(developer: &CurrentUser) -> laravel::Result<Value> {
    let start = FeedbackRead::start(developer).await?;
    let mut cards = cards(developer, start).await?;
    cards.sort_by_key(|card| Reverse(places::position(card.board_position, card.created_at)));
    let covers = cover::of_every_report().await?;
    let waiting = with_a_waiting_reply().await?;
    let mut labels = plan::labels_of_every_report().await?;
    let members = plan::members_of_every_report().await?;
    let names = Names::of(
        cards
            .iter()
            .map(|card| (card.assignee_type.as_deref(), card.assignee_id.as_deref()))
            .chain(members.values().flatten().map(FeedbackMember::as_someone)),
    )
    .await?;

    let reports = cards
        .iter()
        .map(|card| {
            Ok(json!({
                "id": card.id,
                "type": card.r#type,
                "title": card.title,
                "status": card.status,
                "priority": card.priority,
                "created_at": iso(card.created_at),
                "reporter": person::label(
                    card.reporter_name.as_deref(),
                    card.reporter_email.as_deref(),
                ),
                "assignee": names.get((
                    card.assignee_type.as_deref(),
                    card.assignee_id.as_deref(),
                )),
                "cover": covers.get(&card.id).map(attachment).transpose()?,
                "replies": card.replies,
                "internal": card.internal,
                "attachments": card.attachments,
                "news": { "new": card.is_new_to(developer, start), "unread": card.unread },
                "answer": card.reporter_answer,
                "prepared": card.status.is_open() && waiting.contains(&card.id),
                "labels": labels.remove(&card.id).unwrap_or_default(),
                "due_on": card.due_on,
                "members": members
                    .get(&card.id)
                    .into_iter()
                    .flatten()
                    .map(|member| names.get(member.as_someone()))
                    .collect::<Vec<_>>(),
                "tasks": (card.tasks > 0)
                    .then(|| json!({ "done": card.done_tasks, "total": card.tasks })),
            }))
        })
        .collect::<laravel::Result<Vec<_>>>()?;

    Ok(json!({
        "reports": reports,
        "numbers": numbers::of(&cards).await?,
        "labels": plan::labels().await?,
    }))
}

async fn cards(developer: &CurrentUser, start: Timestamp) -> laravel::Result<Vec<Card>> {
    let read_at = col("feedback_reads.read_at");
    let comments = db::table("feedback_comments")
        .select([col("*").count()])
        .filter(FeedbackComment::feedback_item_id.eq(FeedbackItem::id));
    // Nobody is the author of what an agent wrote without a key.
    let is_of_others = FeedbackComment::author_type.is_distinct_from(&developer.kind)
        | FeedbackComment::author_id.is_distinct_from(&developer.id);
    let is_later = col("feedback_comments.created_at").gt(read_at.clone())
        | (read_at.is_null() & FeedbackComment::created_at.gt(start));
    let files = db::table("feedback_attachments")
        .select([col("*").count()])
        .filter(FeedbackAttachment::feedback_item_id.eq(FeedbackItem::id));
    let tasks = db::table("feedback_tasks")
        .join(
            "feedback_checklists",
            FeedbackTask::feedback_checklist_id.eq(FeedbackChecklist::id),
        )
        .select([col("*").count()])
        .filter(FeedbackChecklist::feedback_item_id.eq(FeedbackItem::id));

    db::table("feedback_items")
        .left_join(
            "feedback_reads",
            FeedbackRead::feedback_item_id.eq(FeedbackItem::id) & FeedbackRead::of(developer),
        )
        .select([
            "feedback_items.id",
            "type",
            "title",
            "status",
            "priority",
            "created_at",
            "resolved_at",
            "reporter_type",
            "reporter_id",
            "reporter_name",
            "reporter_email",
            "reporter_answer",
            "assignee_type",
            "assignee_id",
            "board_position",
            "due_on",
            "read_at",
        ])
        .add_select([
            comments
                .clone()
                .filter(FeedbackComment::is_public())
                .alias("replies"),
            comments
                .clone()
                .filter(FeedbackComment::is_internal.eq(true))
                .alias("internal"),
            comments
                .filter(is_of_others)
                .filter(is_later)
                .alias("unread"),
            files.alias("attachments"),
            tasks.clone().alias("tasks"),
            tasks
                .filter(FeedbackTask::done.eq(true))
                .alias("done_tasks"),
        ])
        .order_by(FeedbackItem::created_at.desc())
        .order_by(FeedbackItem::id.desc())
        .get()
        .await
}

async fn with_a_waiting_reply() -> laravel::Result<HashSet<i64>> {
    if !laravel::config().section::<McpSettings>().outcomes_on() {
        return Ok(HashSet::new());
    }

    let reports: Vec<_> = FeedbackPreparedReply::query()
        .filter(FeedbackPreparedReply::waiting())
        .pluck(FeedbackPreparedReply::feedback_item_id)
        .await?;

    Ok(reports.into_iter().collect())
}

#[cfg(test)]
mod tests {
    use std::sync::atomic::Ordering;

    use laravel::model::{create, update};
    use laravel::testing::prelude::*;

    use super::*;
    use crate::actions::reports;
    use crate::documents::developer::queries::count_queries;
    use crate::factories::{add_plan, developer, reporter};
    use crate::models::{AuthorRole, PreparedReplyState, Via};
    use crate::support::{create, with_agents};

    fn create_with_agents() -> Application {
        with_agents("drafts").create()
    }

    async fn each(developer: &CurrentUser, name: &str) -> laravel::Result<Vec<Value>> {
        let board = board(developer).await?;
        let reports = board["reports"].as_array().unwrap();

        Ok(reports.iter().map(|report| report[name].clone()).collect())
    }

    async fn unread(developer: &CurrentUser, report: &FeedbackItem) -> laravel::Result<Value> {
        let news = news(developer, report).await?;

        Ok(news["unread"].clone())
    }

    async fn is_new(developer: &CurrentUser, report: &FeedbackItem) -> laravel::Result<Value> {
        let news = news(developer, report).await?;

        Ok(news["new"].clone())
    }

    async fn news(developer: &CurrentUser, report: &FeedbackItem) -> laravel::Result<Value> {
        let board = board(developer).await?;
        let reports = board["reports"].as_array().unwrap();
        let card = reports.iter().find(|card| card["id"] == report.id);

        Ok(card.unwrap()["news"].clone())
    }

    #[laravel::test(app = create)]
    async fn an_empty_board_has_its_numbers() -> laravel::Result<()> {
        assert_eq!(
            board(&developer().await?).await?,
            json!({
                "reports": [],
                "numbers": {
                    "median": null,
                    "resolved": 0,
                    "by_agent": null,
                    "confirmed": 0,
                    "not_yet": 0,
                },
                "labels": [],
            })
        );
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn the_newest_report_is_first(app: Application) -> laravel::Result<()> {
        app.freeze_second();
        let mut expected = Vec::new();
        for age in [2, 0, 0, 1] {
            let created_at = laravel::now() - age.hours();
            let report = create!(FeedbackItem::factory() { created_at }).await?;
            expected.push(report.id);
        }
        // Of two at the same moment, it is the later one.
        let expected = [expected[2], expected[1], expected[3], expected[0]];

        assert_eq!(each(&developer().await?, "id").await?, expected);
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn a_card_names_its_reporter_as_the_report_does() -> laravel::Result<()> {
        for (reporter_name, reporter_email) in [
            (None, None),
            (Some("  "), Some("rania@app.test")),
            (Some("Rania"), Some("rania@app.test")),
        ] {
            create!(FeedbackItem::factory() { reporter_name, reporter_email }).await?;
        }

        assert_eq!(
            each(&developer().await?, "reporter").await?,
            [json!("Rania"), json!("rania@app.test"), json!(null)]
        );
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn a_card_counts_its_replies_its_notes_and_all_of_its_files() -> laravel::Result<()> {
        let omar = developer().await?;
        let [report, _] = [
            FeedbackItem::factory().create().await?,
            FeedbackItem::factory().create().await?,
        ];
        let note = FeedbackComment::factory()
            .on(&report)
            .internal()
            .create()
            .await?;
        FeedbackComment::factory()
            .on(&report)
            .count(2)
            .create()
            .await?;
        FeedbackAttachment::factory().on(&report).create().await?;
        for name in ["one.png", "two.png", "three.png"] {
            create!(FeedbackAttachment::factory().on(&report) {
                feedback_comment_id: note.id,
                original_name: name,
            })
            .await?;
        }

        assert_eq!(each(&omar, "replies").await?, [0, 2]);
        assert_eq!(each(&omar, "internal").await?, [0, 1]);
        assert_eq!(each(&omar, "attachments").await?, [0, 4]);
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn what_others_wrote_after_a_developer_read_a_report_is_unread(
        app: Application,
    ) -> laravel::Result<()> {
        app.freeze_second();
        let [omar, dana, lena] = [developer().await?, developer().await?, reporter().await?];
        let namesake = CurrentUser {
            kind: "admin".to_owned(),
            ..omar.clone()
        };
        let report = create!(FeedbackItem::factory() { status: Status::Closed }).await?;
        board(&omar).await?;
        app.travel(1.minutes());
        FeedbackRead::mark(report.id, &omar).await?;
        // At the same moment as the read.
        FeedbackComment::factory()
            .on(&report)
            .by(&lena)
            .create()
            .await?;
        assert_eq!(unread(&omar, &report).await?, 0);

        app.travel(1.seconds());
        for (author, count) in [(&lena, 1), (&dana, 2), (&namesake, 3)] {
            FeedbackComment::factory()
                .on(&report)
                .by(author)
                .create()
                .await?;
            assert_eq!(unread(&omar, &report).await?, count);
        }
        FeedbackComment::factory()
            .on(&report)
            .by(&dana)
            .internal()
            .create()
            .await?;
        create!(FeedbackComment::factory().on(&report) { author_role: AuthorRole::Ai }).await?;
        assert_eq!(unread(&omar, &report).await?, 5);

        FeedbackRead::mark(report.id, &omar).await?;
        assert_eq!(unread(&omar, &report).await?, 0);
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn what_a_developer_did_and_what_isnt_a_comment_is_never_unread(
        app: Application,
    ) -> laravel::Result<()> {
        let [omar, dana] = [developer().await?, developer().await?];
        let report = FeedbackItem::factory().create().await?;
        board(&omar).await?;
        app.travel(1.minutes());

        FeedbackComment::factory()
            .on(&report)
            .by(&omar)
            .create()
            .await?;
        FeedbackComment::factory()
            .on(&report)
            .by(&omar)
            .internal()
            .create()
            .await?;
        reports::move_to(report.id, Status::InProgress, Status::New, &dana).await?;
        reports::set_priority(report.id, Some(Priority::High), &dana).await?;
        reports::assign(report.id, Some(&omar), &dana).await?;

        assert_eq!(unread(&omar, &report).await?, 0);
        assert_eq!(unread(&dana, &report).await?, 0);
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn a_report_that_was_never_opened_counts_from_the_first_visit(
        app: Application,
    ) -> laravel::Result<()> {
        app.freeze_second();
        let [omar, dana] = [developer().await?, developer().await?];
        let report = FeedbackItem::factory().create().await?;
        let comment = async || {
            FeedbackComment::factory().on(&report).create().await?;
            unread(&omar, &report).await
        };
        assert_eq!(comment().await?, 0);
        assert_eq!(comment().await?, 0);

        app.travel(1.seconds());
        assert_eq!(comment().await?, 1);
        // The first visit of someone else, and what they opened, is only about them.
        assert_eq!(unread(&dana, &report).await?, 0);
        FeedbackRead::mark(report.id, &dana).await?;
        assert_eq!(comment().await?, 2);
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn an_open_report_is_new_until_a_developer_opens_it(
        app: Application,
    ) -> laravel::Result<()> {
        app.freeze_second();
        let [omar, dana] = [developer().await?, developer().await?];
        let earlier = create!(FeedbackItem::factory() {
            created_at: laravel::now() - 1.seconds()
        })
        .await?;
        let at_once = FeedbackItem::factory().create().await?;
        assert_eq!(is_new(&omar, &earlier).await?, false);
        assert_eq!(is_new(&omar, &at_once).await?, false);

        app.travel(1.seconds());
        let mut report = FeedbackItem::factory().create().await?;
        for (status, expected) in [
            (Status::New, true),
            (Status::InReview, true),
            (Status::InProgress, true),
            (Status::Resolved, false),
            (Status::Closed, false),
            (Status::Declined, false),
            // Somebody opened it again.
            (Status::InProgress, true),
        ] {
            update!(report { status }).await?;
            assert_eq!(is_new(&omar, &report).await?, expected, "{status:?}");
        }

        FeedbackRead::mark(report.id, &dana).await?;
        assert_eq!(is_new(&omar, &report).await?, true);
        FeedbackRead::mark(report.id, &omar).await?;
        assert_eq!(is_new(&omar, &report).await?, false);
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn a_report_of_a_developer_isnt_new_to_them(app: Application) -> laravel::Result<()> {
        let [omar, dana] = [developer().await?, developer().await?];
        for developer in [&omar, &dana] {
            board(developer).await?;
        }
        app.travel(1.minutes());
        let report = create!(FeedbackItem::factory() {
            reporter_type: &omar.kind,
            reporter_id: &omar.id,
        })
        .await?;
        let imported = create!(FeedbackItem::factory() {
            reporter_type: "admin",
            reporter_id: &omar.id,
        })
        .await?;

        assert_eq!(is_new(&omar, &report).await?, false);
        assert_eq!(is_new(&dana, &report).await?, true);
        assert_eq!(is_new(&omar, &imported).await?, true);
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn to_open_the_board_is_not_to_read_its_reports(app: Application) -> laravel::Result<()> {
        let omar = developer().await?;
        board(&omar).await?;
        app.travel(1.minutes());
        let report = FeedbackItem::factory().create().await?;
        FeedbackComment::factory().on(&report).create().await?;

        for _ in 0..2 {
            assert_eq!(
                news(&omar, &report).await?,
                json!({ "new": true, "unread": 1 })
            );
        }
        assert_eq!(FeedbackRead::query().count().await?, 1);
        Ok(())
    }

    #[cfg_attr(not(feature = "mcp"), ignore = "only an agent prepares a reply")]
    #[laravel::test(app = create_with_agents)]
    async fn an_open_report_with_a_waiting_reply_is_marked() -> laravel::Result<()> {
        let omar = developer().await?;
        let mut expected = Vec::new();
        for (status, state, is_marked) in [
            (Status::New, PreparedReplyState::Draft, true),
            (Status::InProgress, PreparedReplyState::Approved, true),
            (Status::New, PreparedReplyState::Discarded, false),
            (Status::InReview, PreparedReplyState::Sent, false),
            // Something else ended the report, and its reply is still there.
            (Status::Closed, PreparedReplyState::Draft, false),
        ] {
            let report = create!(FeedbackItem::factory() { status }).await?;
            create!(FeedbackPreparedReply::factory().on(&report) { state }).await?;
            expected.insert(0, is_marked);
        }

        assert_eq!(each(&omar, "prepared").await?, expected);
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn no_card_is_marked_while_agents_prepare_no_replies() -> laravel::Result<()> {
        let omar = developer().await?;
        let report = FeedbackItem::factory().create().await?;
        FeedbackPreparedReply::factory()
            .on(&report)
            .create()
            .await?;
        let looked_up = count_queries("feedback_prepared_replies");

        assert_eq!(each(&omar, "prepared").await?, [false]);
        assert_eq!(looked_up.load(Ordering::Relaxed), 0);
        Ok(())
    }

    #[laravel::test(app = create_with_agents)]
    async fn more_reports_need_no_more_queries() -> laravel::Result<()> {
        let [omar, dana] = [developer().await?, developer().await?];
        let add = async |count: usize| -> laravel::Result<()> {
            for number in 0..count {
                let assignee = if number % 2 == 0 { &omar } else { &dana };
                let report = create!(FeedbackItem::factory() {
                    assignee_type: &assignee.kind,
                    assignee_id: &assignee.id,
                })
                .await?;
                FeedbackAttachment::factory().on(&report).create().await?;
                FeedbackComment::factory()
                    .on(&report)
                    .count(2)
                    .create()
                    .await?;
                FeedbackPreparedReply::factory()
                    .on(&report)
                    .approved_by(&omar, Via::Board)
                    .create()
                    .await?;
                add_plan(&report).await?;
            }

            Ok(())
        };
        add(3).await?;
        board(&omar).await?;
        let queries = count_queries("");
        assert_eq!(each(&omar, "id").await?.len(), 3);
        let of_three = queries.swap(0, Ordering::Relaxed);

        add(9).await?;
        queries.store(0, Ordering::Relaxed);

        assert_eq!(
            each(&omar, "tasks").await?,
            vec![json!({ "done": 1, "total": 2 }); 12]
        );
        assert_eq!(queries.load(Ordering::Relaxed), of_three);
        Ok(())
    }
}
