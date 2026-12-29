use std::sync::{Arc, Mutex};

use laravel::Application;
use laravel::db::{self, col};
use laravel::http::client::Attachment;
use laravel::testing::TestResponse;
use laravel::testing::prelude::*;
use laravel::time::Timestamp;

use crate::support::pictures::PNG;
use crate::support::{Scenario, User, comment_by, create_recorded, report_address, time_of};

const API: &str = "/feedback-board/api/v1";

// Lena's report, which asks her whether the problem is fixed.
const REPORT: i64 = 8;

struct Case<'a> {
    app: &'a Application,
    scenario: Scenario,
    comment: i64,
}

impl<'a> Case<'a> {
    async fn new(app: &'a Application) -> laravel::Result<Self> {
        let scenario = Scenario::insert(app).await?;
        let comment = comment_by(scenario.person("lena"), "reporter", REPORT, false).await?;

        Ok(Self {
            app,
            scenario,
            comment,
        })
    }

    fn about_the_report(&self) -> [String; 6] {
        [
            format!("/reports/{REPORT}"),
            format!("/reports/{REPORT}/replies"),
            format!("/reports/{REPORT}/answer"),
            format!("/comments/{}/attachments", self.comment),
            format!("/reports/{REPORT}/edit"),
            format!("/comments/{}/edit", self.comment),
        ]
    }

    fn every_path(&self) -> Vec<String> {
        let mut paths = vec!["/config".to_owned(), "/reports".to_owned()];
        paths.extend(self.about_the_report());

        paths
    }

    // No `Accept` header asks for JSON, and the answer is JSON all the same.
    async fn ask(&self, user: Option<&User>, path: &str, query: &str) -> TestResponse {
        let address = format!("{API}{path}?{query}");
        let request = match path.rsplit('/').next() {
            Some("replies") => self.app.post(address).form([("body", "Any news?")]),
            Some("answer") => self
                .app
                .post(address)
                .form([("fixed", "1"), ("asked_at", "2026-06-13T15:00:00+00:00")]),
            Some("attachments") => self
                .app
                .post(address)
                .attach("file", Attachment::from_data(PNG, "after.png")),
            Some("edit") => self.app.post(address).form(json!({
                "title": "Save fails",
                "description": "",
                "body": "Now fixed.",
                "format": "plain",
                "edited_at": "",
            })),
            _ => self.app.get(address),
        };
        let request = request.header("accept", "text/html");

        match user {
            Some(user) => request.acting_as(user).await,
            None => request.await,
        }
    }

    // What a request may add or note.
    async fn written(&self) -> laravel::Result<([u64; 5], Option<String>, Option<Timestamp>)> {
        let edited = |table: &'static str| db::table(table).filter(col("edited_at").is_not_null());
        let answer = db::table("feedback_items")
            .filter(col("id").eq(REPORT))
            .value("reporter_answer")
            .await?;

        Ok((
            [
                db::table("feedback_comments").count().await?,
                db::table("feedback_attachments").count().await?,
                db::table("feedback_activities").count().await?,
                edited("feedback_items").count().await?,
                edited("feedback_comments").count().await?,
            ],
            answer,
            time_of(REPORT, "reporter_read_at").await?,
        ))
    }
}

#[laravel::test(app = create_recorded)]
async fn a_guest_gets_nothing(app: Application) -> laravel::Result<()> {
    let case = Case::new(&app).await?;
    let before = case.written().await?;

    for path in case.every_path() {
        case.ask(None, &path, "")
            .await
            .assert_unauthorized()
            .assert_exact_json(json!({ "message": "Unauthenticated." }));
    }

    assert_eq!(case.written().await?, before);
    Ok(())
}

#[laravel::test(app = create_recorded)]
async fn the_reporter_gets_an_answer(app: Application) -> laravel::Result<()> {
    let case = Case::new(&app).await?;

    for path in case.every_path() {
        case.ask(Some(case.scenario.person("lena")), &path, "")
            .await
            .assert_successful()
            .assert_header("content-type", "application/json");
    }
    Ok(())
}

#[laravel::test(app = create_recorded)]
async fn a_report_is_its_reporters_alone(app: Application) -> laravel::Result<()> {
    let case = Case::new(&app).await?;
    let before = case.written().await?;

    for person in ["yara", "omar"] {
        for path in case.about_the_report() {
            case.ask(Some(case.scenario.person(person)), &path, "")
                .await
                .assert_forbidden()
                .assert_header("content-type", "application/json");
        }
    }

    assert_eq!(case.written().await?, before);
    Ok(())
}

#[laravel::test(app = create_recorded)]
async fn a_page_of_someone_who_signed_out_gets_nothing(app: Application) -> laravel::Result<()> {
    let case = Case::new(&app).await?;
    let before = case.written().await?;
    let page = report_address(&app, case.scenario.person("yara"), "en").await;
    let (_, query) = page.split_once('?').unwrap();

    for path in case.every_path() {
        case.ask(Some(case.scenario.person("lena")), &path, query)
            .await
            .assert_unauthorized()
            .assert_exact_json(json!({ "message": "Unauthenticated." }));
    }

    assert_eq!(case.written().await?, before);
    Ok(())
}

#[laravel::test(app = create_recorded)]
async fn what_is_not_there_is_not_found(app: Application) -> laravel::Result<()> {
    let case = Case::new(&app).await?;
    let queries: Arc<Mutex<Vec<String>>> = Arc::default();
    db::listen({
        let queries = Arc::clone(&queries);
        move |query| queries.lock().unwrap().push(query.sql.to_string())
    });

    // More than a column of the database takes is no reason to ask it.
    for (id, is_asked) in [
        ("999", true),
        ("abc", false),
        ("9223372036854775808", false),
    ] {
        for path in [
            format!("/reports/{id}"),
            format!("/reports/{id}/attachments"),
            format!("/reports/{id}/replies"),
            format!("/reports/{id}/answer"),
            format!("/comments/{id}/attachments"),
            format!("/reports/{id}/edit"),
            format!("/comments/{id}/edit"),
        ] {
            queries.lock().unwrap().clear();

            case.ask(Some(case.scenario.person("lena")), &path, "")
                .await
                .assert_not_found()
                .assert_header("content-type", "application/json");

            let queries = queries.lock().unwrap();
            assert_eq!(!queries.is_empty(), is_asked, "{path}: {queries:?}");
        }
    }
    Ok(())
}
