use std::sync::{Arc, Mutex};

use laravel::Application;
use laravel::db::{self, values};
use laravel::testing::TestResponse;
use laravel::testing::prelude::*;
use serde_json::Value;

use crate::support::{REPORTS, User, comment_by, create, file_of, send_report};

async fn list(app: &Application, user: &User) -> Value {
    let answer = app.get(REPORTS).acting_as(user).await;
    answer.assert_ok();

    answer.json()["data"].clone()
}

async fn open(app: &Application, user: &User, report: i64) -> TestResponse {
    app.get(format!("{REPORTS}/{report}")).acting_as(user).await
}

async fn sent_by(app: &Application, user: &User) -> i64 {
    send_report(app, user).await["id"].as_i64().unwrap()
}

async fn change(report: i64, values: db::Values) -> laravel::Result<()> {
    db::table("feedback_items")
        .filter(db::col("id").eq(report))
        .update(values)
        .await?;

    Ok(())
}

fn each<'a>(items: &'a Value, name: &str) -> Vec<&'a Value> {
    let items = items.as_array().unwrap();

    items.iter().map(|item| &item[name]).collect()
}

fn count_queries() -> Arc<Mutex<usize>> {
    let count: Arc<Mutex<usize>> = Arc::default();
    db::listen({
        let count = Arc::clone(&count);
        move |_| *count.lock().unwrap() += 1
    });

    count
}

#[laravel::test(app = create)]
async fn the_latest_activity_is_first(app: Application) -> laravel::Result<()> {
    let lena = User::factory().create().await?;
    let omar = User::factory().developer().create().await?;
    let answered = sent_by(&app, &lena).await;
    app.travel(1.days());
    let old = sent_by(&app, &lena).await;
    sent_by(&app, &omar).await;
    app.travel(1.days());
    let new = sent_by(&app, &lena).await;
    change(
        answered,
        values! { reporter_activity_at: laravel::now() + 1.hours() },
    )
    .await?;
    // A row that something else wrote.
    let imported = sent_by(&app, &lena).await;
    change(
        imported,
        values! {
            created_at: laravel::now() - 90.minutes(),
            reporter_activity_at: None::<laravel::time::Timestamp>,
        },
    )
    .await?;

    assert_eq!(
        each(&list(&app, &lena).await, "id"),
        [answered, new, imported, old]
    );
    Ok(())
}

#[laravel::test(app = create)]
async fn the_replies_that_the_reporter_can_read_are_counted(
    app: Application,
) -> laravel::Result<()> {
    app.freeze_second();
    let lena = User::factory().create().await?;
    let omar = User::factory().developer().create().await?;
    let report = sent_by(&app, &lena).await;
    let counts = async || {
        let list = list(&app, &lena).await;
        [list[0]["replies"].clone(), list[0]["unread"].clone()]
    };

    // Not later than the report, so nothing new.
    comment_by(&omar, "developer", report, false).await?;
    assert_eq!(counts().await, [1, 0]);

    app.travel(1.minutes());
    comment_by(&omar, "developer", report, false).await?;
    comment_by(&omar, "ai", report, false).await?;
    comment_by(&omar, "developer", report, true).await?;
    comment_by(&lena, "reporter", report, false).await?;
    comment_by(&lena, "reporter", report, false).await?;
    assert_eq!(counts().await, [5, 2]);
    assert_eq!(counts().await, [5, 2]);

    open(&app, &lena, report).await.assert_ok();
    assert_eq!(counts().await, [5, 0]);

    app.travel(1.minutes());
    comment_by(&omar, "developer", report, false).await?;
    assert_eq!(counts().await, [6, 1]);
    Ok(())
}

#[laravel::test(app = create)]
async fn a_user_without_reports_has_an_empty_list(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;

    let answer = app.get(REPORTS).acting_as(&user).await;

    answer
        .assert_ok()
        .assert_header("cache-control", "no-store, private");
    assert_eq!(answer.json(), json!({ "data": [] }));
    Ok(())
}

#[laravel::test(app = create)]
async fn someone_who_may_not_report_still_follows_their_reports(
    app: Application,
) -> laravel::Result<()> {
    let mut user = User::factory().create().await?;
    let report = sent_by(&app, &user).await;
    laravel::model::update!(user { can_report: false }).await?;

    assert_eq!(each(&list(&app, &user).await, "id"), [report]);
    open(&app, &user, report).await.assert_ok();

    let nobody = User::factory().follower().create().await?;
    app.get(REPORTS).acting_as(&nobody).await.assert_forbidden();
    Ok(())
}

#[laravel::test(app = create)]
async fn more_reports_and_comments_take_no_more_queries(app: Application) -> laravel::Result<()> {
    let lena = User::factory().create().await?;
    let omar = User::factory().developer().create().await?;
    let queries = count_queries();
    let run = async |address: &str| {
        *queries.lock().unwrap() = 0;
        app.get(address).acting_as(&lena).await.assert_ok();
        *queries.lock().unwrap()
    };
    let mut report = 0;
    let mut counts = Vec::new();

    for more in [1, 8] {
        for _ in 0..more {
            report = sent_by(&app, &lena).await;
        }
        for _ in 0..more {
            let comment = comment_by(&omar, "developer", report, false).await?;
            file_of(report, Some(comment), "a.png").await?;
            file_of(report, None, "b.png").await?;
        }

        counts.push([
            run(REPORTS).await,
            run(&format!("{REPORTS}/{report}")).await,
        ]);
    }

    assert_eq!(counts[0], counts[1]);
    Ok(())
}

#[laravel::test(app = create)]
async fn a_report_says_until_when_it_was_read_before(app: Application) -> laravel::Result<()> {
    app.travel_to(
        "2026-10-30T09:00:00Z"
            .parse::<laravel::time::Timestamp>()
            .unwrap(),
    );
    let lena = User::factory().create().await?;
    let [report, other] = [sent_by(&app, &lena).await, sent_by(&app, &lena).await];
    let column =
        async |report: i64, column: &str| -> laravel::Result<Option<laravel::time::Timestamp>> {
            db::table("feedback_items")
                .filter(db::col("id").eq(report))
                .value(column)
                .await
        };
    let changed = column(report, "updated_at").await?;
    app.travel(1.days());

    let first = open(&app, &lena, report).await;
    app.travel(5.minutes());
    let second = open(&app, &lena, report).await;

    first
        .assert_ok()
        .assert_header("cache-control", "no-store, private");
    assert_eq!(
        first.json()["data"]["read_before"],
        "2026-10-30T09:00:00+00:00"
    );
    assert_eq!(
        second.json()["data"]["read_before"],
        "2026-10-31T09:00:00+00:00"
    );
    assert_eq!(
        column(report, "reporter_read_at").await?,
        Some(laravel::now().timestamp())
    );
    assert_eq!(column(report, "updated_at").await?, changed);
    assert_eq!(column(other, "reporter_read_at").await?, None);
    Ok(())
}

#[laravel::test(app = create)]
async fn a_reply_that_comes_while_the_report_is_read_stays_unread(
    app: Application,
) -> laravel::Result<()> {
    let lena = User::factory().create().await?;
    let report = sent_by(&app, &lena).await;
    let order: Arc<Mutex<Vec<&str>>> = Arc::default();
    db::listen({
        let order = Arc::clone(&order);
        move |query| {
            let sql = query.sql.replace(['"', '`'], "");
            for step in ["update feedback_items", "from feedback_comments"] {
                if sql.contains(step) {
                    order.lock().unwrap().push(step);
                }
            }
        }
    });

    open(&app, &lena, report).await.assert_ok();

    assert_eq!(
        *order.lock().unwrap(),
        ["update feedback_items", "from feedback_comments"]
    );
    Ok(())
}

#[laravel::test(app = create)]
async fn the_conversation_starts_with_the_oldest(app: Application) -> laravel::Result<()> {
    let lena = User::factory().create().await?;
    let omar = User::factory().developer().create().await?;
    let report = sent_by(&app, &lena).await;
    app.travel(1.hours());
    let agent = comment_by(&omar, "ai", report, false).await?;
    app.travel(-30.minutes());
    let mine = comment_by(&lena, "reporter", report, false).await?;
    let theirs = comment_by(&omar, "developer", report, false).await?;

    let answer = open(&app, &lena, report).await.json();

    let comments = &answer["data"]["comments"];
    assert_eq!(each(comments, "id"), [mine, theirs, agent]);
    assert_eq!(each(comments, "role"), ["reporter", "developer", "ai"]);
    assert_eq!(each(comments, "mine"), [true, false, false]);
    Ok(())
}

#[laravel::test(app = create)]
async fn a_file_is_where_it_was_sent(app: Application) -> laravel::Result<()> {
    let lena = User::factory().create().await?;
    let omar = User::factory().developer().create().await?;
    let report = sent_by(&app, &lena).await;
    let reply = comment_by(&omar, "developer", report, false).await?;
    let note = comment_by(&omar, "developer", report, true).await?;
    let own = file_of(report, None, "own.png").await?;
    let sent = file_of(report, Some(reply), "sent.png").await?;
    file_of(report, Some(note), "secret.png").await?;

    let answer = open(&app, &lena, report).await.json();

    let data = &answer["data"];
    assert_eq!(each(&data["attachments"], "id"), [own]);
    assert_eq!(each(&data["comments"], "id"), [reply]);
    assert_eq!(each(&data["comments"][0]["attachments"], "id"), [sent]);
    Ok(())
}

#[laravel::test(app = create)]
async fn a_developer_who_reported_it_reads_no_notes_here_either(
    app: Application,
) -> laravel::Result<()> {
    let omar = User::factory().developer().create().await?;
    let report = sent_by(&app, &omar).await;
    comment_by(&omar, "developer", report, true).await?;

    let answer = open(&app, &omar, report).await.json();

    assert_eq!(answer["data"]["comments"], json!([]));
    assert_eq!(list(&app, &omar).await[0]["replies"], 0);
    Ok(())
}

#[laravel::test(app = create)]
async fn the_reporter_is_asked_for_two_weeks(app: Application) -> laravel::Result<()> {
    app.freeze_second();
    let lena = User::factory().create().await?;
    let report = sent_by(&app, &lena).await;
    let asked = async || open(&app, &lena, report).await.json()["data"]["asked_at"].clone();
    change(
        report,
        values! { status: "resolved", resolved_at: laravel::now() },
    )
    .await?;
    let resolved_at = laravel::now()
        .strftime("%Y-%m-%dT%H:%M:%S+00:00")
        .to_string();

    app.travel(14.days());
    app.travel(-1.seconds());
    assert_eq!(asked().await, json!(resolved_at));

    app.travel(1.seconds());
    assert_eq!(asked().await, Value::Null);
    Ok(())
}

#[laravel::test(app = create)]
async fn a_blank_description_or_address_is_none(app: Application) -> laravel::Result<()> {
    let lena = User::factory().create().await?;
    let report = sent_by(&app, &lena).await;

    for meta in [
        json!({ "url": " " }),
        json!({ "url": 7 }),
        json!([]),
        Value::Null,
    ] {
        change(report, values! { description: " \n", meta: meta }).await?;

        let answer = open(&app, &lena, report).await.json();

        assert_eq!(answer["data"]["description"], Value::Null);
        assert_eq!(answer["data"]["page_url"], Value::Null);
    }
    Ok(())
}
