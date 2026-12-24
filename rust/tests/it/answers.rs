use feedback_board::{FeedbackReopened, FeedbackReplied, FeedbackStatusChanged, Status};
use laravel::db::{self, col, values};
use laravel::testing::prelude::*;
use laravel::testing::{TestRequest, TestResponse};
use laravel::time::Timestamp;
use laravel::{Application, event};
use serde_json::Value;

use crate::support::{REPORTS, User, comment_by, create, send_report, time_of};

const ASKED_AT: &str = "2026-10-31T09:00:00+00:00";

struct Reporter<'a> {
    app: &'a Application,
    user: User,
    report: i64,
}

impl<'a> Reporter<'a> {
    // Their report was resolved three hours ago.
    async fn new(app: &'a Application) -> laravel::Result<Self> {
        app.travel_to(time("2026-10-30T12:00:00Z"));
        let user = User::factory().create().await?;
        let report = send_report(app, &user).await["id"].as_i64().unwrap();
        app.travel_to(time("2026-10-31T12:00:00Z"));
        let reporter = Self { app, user, report };
        reporter
            .change(values! { status: "resolved", resolved_at: time("2026-10-31T09:00:00.25Z") })
            .await?;

        Ok(reporter)
    }

    async fn change(&self, values: db::Values) -> laravel::Result<()> {
        db::table("feedback_items")
            .filter(col("id").eq(self.report))
            .update(values)
            .await?;

        Ok(())
    }

    fn write(&self) -> TestRequest {
        self.app
            .post(format!("{REPORTS}/{}/answer", self.report))
            .acting_as(&self.user)
    }

    async fn answer(&self, body: Value) -> TestResponse {
        self.write().json(body).await
    }
}

fn time(text: &str) -> Timestamp {
    text.parse().unwrap()
}

async fn count(table: &str) -> laravel::Result<i64> {
    Ok(db::table(table).count().await?.try_into()?)
}

#[laravel::test(app = create)]
async fn a_yes_confirms_the_fix_and_tells_nobody(app: Application) -> laravel::Result<()> {
    let reporter = Reporter::new(&app).await?;
    let report = app
        .get(format!("{REPORTS}/{}", reporter.report))
        .acting_as(&reporter.user)
        .await;
    let asked_at = report.json()["data"]["asked_at"].clone();
    assert_eq!(asked_at, ASKED_AT);
    app.travel(1.minutes());
    let events = event::fake();

    let answer = reporter
        .answer(json!({ "fixed": true, "asked_at": asked_at, "note": "Not needed." }))
        .await;

    answer
        .assert_ok()
        .assert_header("cache-control", "no-store, private");
    let data = &answer.json()["data"];
    assert_eq!(data["confirmed"], true);
    assert_eq!(data["asked_at"], Value::Null);
    assert_eq!(data["status"], "resolved");
    assert_eq!(data["comments"], json!([]));
    assert_eq!(data["read_before"], "2026-10-31T12:00:00+00:00");
    app.assert_database_has(
        "feedback_items",
        json!({
            "id": reporter.report,
            "status": "resolved",
            "reporter_answer": "fixed",
        }),
    )
    .await;
    let now = Some(laravel::now().timestamp());
    assert_eq!(time_of(reporter.report, "reporter_answered_at").await?, now);
    assert_eq!(
        time_of(reporter.report, "reporter_activity_at").await?,
        time_of(reporter.report, "created_at").await?
    );
    app.assert_database_has(
        "feedback_activities",
        json!({
            "feedback_item_id": reporter.report,
            "action": "reporter_confirmed",
            "actor_type": "user",
            "actor_id": reporter.user.id.to_string(),
            "properties": null,
        }),
    )
    .await;
    events.assert_not_dispatched::<FeedbackReplied>();
    events.assert_not_dispatched::<FeedbackStatusChanged>();
    events.assert_not_dispatched::<FeedbackReopened>();
    Ok(())
}

#[laravel::test(app = create)]
async fn a_not_yet_opens_the_report_again(app: Application) -> laravel::Result<()> {
    let reporter = Reporter::new(&app).await?;
    let events = event::fake();

    let answer = reporter
        .answer(json!({
            "fixed": false,
            "asked_at": ASKED_AT,
            "note": "Only the first page is right.",
        }))
        .await;

    answer.assert_ok();
    let data = &answer.json()["data"];
    assert_eq!(data["status"], "in_review");
    assert_eq!(data["confirmed"], false);
    assert_eq!(data["asked_at"], Value::Null);
    let note = &data["comments"][0];
    assert_eq!(note["body"], "Only the first page is right.");
    assert_eq!(note["role"], "reporter");
    assert_eq!(note["mine"], true);
    app.assert_database_has(
        "feedback_items",
        json!({
            "id": reporter.report,
            "status": "in_review",
            "resolved_at": null,
            "reporter_answer": "not_fixed",
        }),
    )
    .await;
    let now = Some(laravel::now().timestamp());
    for column in ["reporter_answered_at", "reporter_activity_at"] {
        assert_eq!(time_of(reporter.report, column).await?, now);
    }
    app.assert_database_has(
        "feedback_activities",
        json!({
            "action": "reporter_reopened",
            "actor_id": reporter.user.id.to_string(),
            "properties": { "comment_id": note["id"] },
        }),
    )
    .await;
    app.assert_database_has(
        "feedback_activities",
        json!({ "action": "status_changed", "from_status": "resolved", "to_status": "in_review" }),
    )
    .await;
    events.assert_dispatched_times::<FeedbackReopened>(1);
    events.assert_dispatched_where::<FeedbackReopened>(|event| {
        event.report_id == reporter.report && note["id"].as_i64() == event.comment_id
    });
    events.assert_dispatched_where::<FeedbackReplied>(|event| event.is_quiet);
    events.assert_dispatched_where::<FeedbackStatusChanged>(|event| event.to == Status::InReview);
    Ok(())
}

#[laravel::test(app = create)]
async fn a_not_yet_needs_no_note(app: Application) -> laravel::Result<()> {
    let events = event::fake();

    for note in [json!(null), json!(" \n ")] {
        let reporter = Reporter::new(&app).await?;

        let answer = reporter
            .answer(json!({ "fixed": false, "asked_at": ASKED_AT, "note": note }))
            .await;

        answer.assert_ok();
        assert_eq!(answer.json()["data"]["status"], "in_review");
        assert_eq!(answer.json()["data"]["comments"], json!([]));
    }
    app.assert_database_has(
        "feedback_activities",
        json!({ "action": "reporter_reopened", "properties": null }),
    )
    .await;
    events.assert_dispatched_where::<FeedbackReopened>(|event| event.comment_id.is_none());
    Ok(())
}

#[laravel::test(app = create)]
async fn a_form_can_answer_too(app: Application) -> laravel::Result<()> {
    let reporter = Reporter::new(&app).await?;

    let answer = reporter
        .write()
        .form([("fixed", "1"), ("asked_at", ASKED_AT)])
        .await;

    answer.assert_ok();
    assert_eq!(answer.json()["data"]["confirmed"], true);
    Ok(())
}

#[laravel::test(app = create)]
async fn a_late_answer_changes_nothing_and_shows_the_report(
    app: Application,
) -> laravel::Result<()> {
    let events = event::fake();

    for (meanwhile, expected) in [
        (
            values! { status: "in_progress", resolved_at: None::<Timestamp> },
            json!(["in_progress", null, false]),
        ),
        (
            values! { reporter_answer: "fixed" },
            json!(["resolved", null, true]),
        ),
        (
            values! { resolved_at: time("2026-10-31T11:00:00Z") },
            json!(["resolved", "2026-10-31T11:00:00+00:00", false]),
        ),
    ] {
        let reporter = Reporter::new(&app).await?;
        reporter.change(meanwhile).await?;
        let before = [
            count("feedback_comments").await?,
            count("feedback_activities").await?,
        ];

        let answer = reporter
            .answer(json!({ "fixed": false, "asked_at": ASKED_AT, "note": "Still wrong." }))
            .await;

        answer
            .assert_status(409)
            .assert_header("cache-control", "no-store, private");
        let body = answer.json();
        assert_eq!(body["code"], "late");
        assert_eq!(
            body["message"],
            "This report has changed since you opened it. This is how it stands now."
        );
        let data = &body["data"];
        assert_eq!(data["id"], reporter.report);
        assert_eq!(
            json!([data["status"], data["asked_at"], data["confirmed"]]),
            expected
        );
        assert_eq!(
            [
                count("feedback_comments").await?,
                count("feedback_activities").await?,
            ],
            before
        );
        assert_eq!(
            time_of(reporter.report, "reporter_read_at").await?,
            Some(laravel::now().timestamp())
        );
    }
    events.assert_not_dispatched::<FeedbackReopened>();
    Ok(())
}

#[laravel::test(app = create)]
async fn nobody_waits_for_an_answer_after_two_weeks(app: Application) -> laravel::Result<()> {
    let reporter = Reporter::new(&app).await?;
    app.travel(15.days());

    let answer = reporter
        .answer(json!({ "fixed": true, "asked_at": ASKED_AT }))
        .await;

    answer.assert_status(409);
    assert_eq!(answer.json()["code"], "late");
    app.assert_database_has(
        "feedback_items",
        json!({ "id": reporter.report, "reporter_answer": null }),
    )
    .await;
    Ok(())
}

#[laravel::test(app = create)]
async fn only_the_first_of_two_answers_counts(app: Application) -> laravel::Result<()> {
    let reporter = Reporter::new(&app).await?;
    let answer = |fixed: bool| reporter.answer(json!({ "fixed": fixed, "asked_at": ASKED_AT }));

    answer(false).await.assert_ok();

    answer(true).await.assert_status(409);
    app.assert_database_has("feedback_items", json!({ "reporter_answer": "not_fixed" }))
        .await;
    Ok(())
}

#[laravel::test(app = create)]
async fn an_answer_is_checked(app: Application) -> laravel::Result<()> {
    let reporter = Reporter::new(&app).await?;

    for (field, value) in [
        ("fixed", json!(null)),
        ("fixed", json!("maybe")),
        ("asked_at", json!(null)),
        ("asked_at", json!("last week-ish")),
        ("asked_at", json!(["2026-10-31"])),
        ("note", json!(["a"])),
        ("note", json!("a".repeat(16_001))),
        ("note", json!("a\0b")),
    ] {
        let mut body = json!({ "fixed": true, "asked_at": ASKED_AT });
        body[field] = value;

        reporter.answer(body).await.assert_invalid(&[field]);
    }
    app.assert_database_has(
        "feedback_items",
        json!({ "reporter_answer": null, "reporter_read_at": null }),
    )
    .await;
    Ok(())
}

#[laravel::test(app = create)]
async fn replies_and_answers_have_one_limit(app: Application) -> laravel::Result<()> {
    app.freeze_time();
    let reporter = Reporter::new(&app).await?;
    let other = Reporter::new(&app).await?;
    let reply = |reporter: &Reporter<'_>| {
        app.post(format!("{REPORTS}/{}/replies", reporter.report))
            .acting_as(&reporter.user)
            .json(json!({ "body": "Any news?" }))
    };

    for _ in 0..10 {
        reply(&reporter).await.assert_status(201);
        reporter.answer(json!({})).await.assert_status(422);
    }

    reply(&reporter)
        .await
        .assert_status(429)
        .assert_header("cache-control", "no-store, private");
    reporter.answer(json!({})).await.assert_status(429);
    app.assert_database_count("feedback_comments", 10).await;
    reply(&other).await.assert_status(201);
    Ok(())
}

#[laravel::test(app = create)]
async fn a_reply_leaves_the_question_open(app: Application) -> laravel::Result<()> {
    let reporter = Reporter::new(&app).await?;
    comment_by(&reporter.user, "reporter", reporter.report, false).await?;

    reporter
        .answer(json!({ "fixed": true, "asked_at": ASKED_AT }))
        .await
        .assert_ok();
    Ok(())
}
