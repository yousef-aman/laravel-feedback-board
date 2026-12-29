use laravel::Application;
use laravel::http::client::Attachment;
use laravel::model::update;
use laravel::testing::prelude::*;
use serde_json::Value;

use crate::support::{
    REPORTS, Scenario, assert_recorded, create_recorded, document, pictures, recording,
};

#[cfg(feature = "mcp")]
const AGENT_KEYS: &str = "/feedback-board/api/v1/agent-keys";

#[laravel::test(app = create_recorded)]
async fn the_button_of_a_reporter(app: Application) -> laravel::Result<()> {
    let scenario = Scenario::insert(&app).await?;

    let answer = app
        .get("/feedback-board/api/v1/config?lang=en")
        .acting_as(scenario.person("lena"))
        .await;

    answer.assert_ok();
    assert_recorded("config-form", &answer.json());
    Ok(())
}

#[laravel::test(app = create_recorded)]
async fn the_link_of_someone_who_may_not_report_any_more(app: Application) -> laravel::Result<()> {
    let scenario = Scenario::insert(&app).await?;
    let mut lena = scenario.person("lena").clone();
    update!(lena { can_report: false }).await?;

    let answer = app
        .get("/feedback-board/api/v1/config?lang=en")
        .acting_as(&lena)
        .await;

    answer.assert_ok();
    assert_recorded("config-reports", &answer.json());
    Ok(())
}

#[laravel::test(app = create_recorded)]
async fn the_screen_of_the_reporters(app: Application) -> laravel::Result<()> {
    let scenario = Scenario::insert(&app).await?;

    let page = app
        .get("/feedback-board/feedback")
        .acting_as(scenario.person("lena"))
        .await;

    assert_recorded("reports-screen", &document(&page.text()).unwrap());
    Ok(())
}

#[cfg(feature = "mcp")]
#[laravel::test(app = create_recorded)]
async fn the_screen_of_the_developers(app: Application) -> laravel::Result<()> {
    let scenario = Scenario::insert(&app).await?;

    let page = app
        .get("/feedback-board/feedback/board")
        .acting_as(scenario.person("omar"))
        .await;

    assert_recorded("board-screen", &document(&page.text()).unwrap());
    Ok(())
}

#[laravel::test(app = create_recorded)]
async fn a_new_report_and_its_file(app: Application) -> laravel::Result<()> {
    let scenario = Scenario::insert(&app).await?;
    let lena = scenario.person("lena");
    let button = app
        .get("/feedback-board/api/v1/config?lang=en")
        .acting_as(lena)
        .await
        .json();

    let report = app
        .post(button["data"]["urls"]["reports"].as_str().unwrap())
        .acting_as(lena)
        .json(json!({
            "type": "bug",
            "title": "The search finds nothing",
            "description": "Not even my own name.",
        }))
        .await;

    report.assert_status(201);
    assert_recorded("report-created", &report.json());

    let file = app
        .post(
            report.json()["data"]["attachments"]["url"]
                .as_str()
                .unwrap(),
        )
        .acting_as(lena)
        .attach("file", Attachment::from_data(pictures::PNG, "search.png"))
        .await;

    file.assert_status(201);
    assert_recorded("report-attachment", &file.json());
    Ok(())
}

#[laravel::test(app = create_recorded)]
async fn the_reports_of_a_reporter(app: Application) -> laravel::Result<()> {
    let scenario = Scenario::insert(&app).await?;

    let answer = app.get(REPORTS).acting_as(scenario.person("lena")).await;

    answer.assert_ok();
    assert_recorded("reports", &answer.json());
    Ok(())
}

#[laravel::test(app = create_recorded)]
async fn a_report_as_its_reporter_reads_it(app: Application) -> laravel::Result<()> {
    let scenario = Scenario::insert(&app).await?;

    for (recording, person, id) in [
        ("report-closed", "lena", 1),
        ("report-declined", "lena", 2),
        ("report-confirmed", "lena", 3),
        ("report-reopened", "lena", 4),
        ("report-conversation", "lena", 5),
        ("report-asking", "lena", 8),
        ("report-waiting", "lena", 10),
        ("report-suggestion", "yara", 7),
        ("report-own", "omar", 6),
    ] {
        let answer = app
            .get(format!("{REPORTS}/{id}"))
            .acting_as(scenario.person(person))
            .await;

        answer.assert_ok();
        assert_recorded(recording, &answer.json());
    }
    Ok(())
}

#[laravel::test(app = create_recorded)]
async fn a_reply_with_an_image(app: Application) -> laravel::Result<()> {
    let scenario = Scenario::insert(&app).await?;

    let answer = app
        .post(format!("{REPORTS}/10/replies"))
        .acting_as(scenario.person("lena"))
        .form([("body", "I found it: under \"Addresses\".")])
        .attach(
            "file",
            Attachment::from_data(pictures::PNG, "addresses.png"),
        )
        .await;

    answer.assert_status(201);
    assert_recorded("report-reply", &answer.json());
    Ok(())
}

async fn assert_answer_recorded(
    app: &Application,
    recording: &str,
    status: u16,
    body: Value,
) -> laravel::Result<()> {
    let scenario = Scenario::insert(app).await?;

    let answer = app
        .post(format!("{REPORTS}/8/answer"))
        .acting_as(scenario.person("lena"))
        .json(body)
        .await;

    answer.assert_status(status);
    assert_recorded(recording, &answer.json());
    Ok(())
}

#[laravel::test(app = create_recorded)]
async fn an_answer_that_confirms_the_fix(app: Application) -> laravel::Result<()> {
    let body = json!({ "fixed": true, "asked_at": "2026-06-13T15:00:00+00:00" });

    assert_answer_recorded(&app, "report-answered-yes", 200, body).await
}

#[laravel::test(app = create_recorded)]
async fn an_answer_that_opens_the_report_again(app: Application) -> laravel::Result<()> {
    let body = json!({
        "fixed": false,
        "asked_at": "2026-06-13T15:00:00+00:00",
        "note": "It works on my computer, not on my phone.",
    });

    assert_answer_recorded(&app, "report-answered-no", 200, body).await
}

#[laravel::test(app = create_recorded)]
async fn an_answer_about_an_earlier_resolution(app: Application) -> laravel::Result<()> {
    let body = json!({ "fixed": true, "asked_at": "2026-06-12T18:00:00+00:00" });

    assert_answer_recorded(&app, "report-refused-answer", 409, body).await
}

#[laravel::test(app = create_recorded)]
async fn a_file_that_comes_too_late(app: Application) -> laravel::Result<()> {
    let scenario = Scenario::insert(&app).await?;

    let answer = app
        .post("/feedback-board/api/v1/reports/10/attachments")
        .acting_as(scenario.person("lena"))
        .attach("file", Attachment::from_data(pictures::PNG, "late.png"))
        .await;

    answer.assert_status(409);
    assert_recorded("report-refused-attachment", &answer.json());
    Ok(())
}

#[cfg(feature = "mcp")]
#[laravel::test(app = create_recorded)]
async fn the_agent_keys_of_a_developer(app: Application) -> laravel::Result<()> {
    let scenario = Scenario::insert(&app).await?;
    let omar = scenario.person("omar");

    let keys = app.get(AGENT_KEYS).acting_as(omar).await;

    keys.assert_ok();
    assert_recorded("agent-keys", &keys.json());

    let issued = app
        .post(AGENT_KEYS)
        .acting_as(omar)
        .json(json!({ "name": "phone", "level": "drafts" }))
        .await;

    issued.assert_status(201);
    assert_recorded("agent-keys-issued", &issued.json());
    Ok(())
}

#[cfg(feature = "mcp")]
#[laravel::test(app = create_recorded)]
async fn a_revoked_agent_key(app: Application) -> laravel::Result<()> {
    let scenario = Scenario::insert(&app).await?;

    let answer = app
        .post(format!("{AGENT_KEYS}/1/revoke"))
        .acting_as(scenario.person("omar"))
        .await;

    answer.assert_ok();
    assert_recorded("agent-keys-revoked", &answer.json());
    Ok(())
}

#[laravel::test(app = create_recorded)]
async fn an_image_for_a_comment(app: Application) -> laravel::Result<()> {
    let scenario = Scenario::insert(&app).await?;
    let lena = scenario.person("lena");
    let reply = app
        .post(format!("{REPORTS}/10/replies"))
        .acting_as(lena)
        .json(json!({ "body": "Here it is." }))
        .await
        .json();
    let add = |comment: &Value, name: &str| {
        app.post(format!(
            "/feedback-board/api/v1/comments/{comment}/attachments"
        ))
        .acting_as(lena)
        .form([("key", "menu20260615")])
        .attach("file", Attachment::from_data(pictures::PNG, name))
    };

    let image = add(&reply["data"]["comment_id"], "menu.png").await;
    let late = add(&json!(13), "late.png").await;

    image.assert_status(201);
    assert_recorded("comment-attachment", &image.json());
    late.assert_status(409);
    assert_recorded("comment-refused-attachment", &late.json());
    Ok(())
}

async fn assert_edit_recorded(
    app: &Application,
    recording: &str,
    status: u16,
    (person, path): (&str, &str),
    body: Value,
) -> laravel::Result<()> {
    let scenario = Scenario::insert(app).await?;

    let answer = app
        .post(format!("/feedback-board/api/v1/{path}/edit"))
        .acting_as(scenario.person(person))
        .json(body)
        .await;

    answer.assert_status(status);
    assert_recorded(recording, &answer.json());
    Ok(())
}

#[laravel::test(app = create_recorded)]
async fn an_edited_report(app: Application) -> laravel::Result<()> {
    let body = json!({
        "title": "التقويم الهجري في الفواتير",
        "description": "نحتاج التاريخ **الهجري** بجانب الميلادي.",
        "format": "markdown",
        "edited_at": "2026-06-11T06:45:00+00:00",
    });

    assert_edit_recorded(&app, "report-edited", 200, ("yara", "reports/7"), body).await
}

#[laravel::test(app = create_recorded)]
async fn an_edit_of_a_closed_report(app: Application) -> laravel::Result<()> {
    let body = json!({
        "title": "The footer says 2025",
        "description": null,
        "format": "plain",
        "edited_at": null,
    });

    assert_edit_recorded(
        &app,
        "report-refused-edit",
        409,
        ("lena", "reports/1"),
        body,
    )
    .await
}

#[laravel::test(app = create_recorded)]
async fn an_edited_comment(app: Application) -> laravel::Result<()> {
    let body = json!({
        "body": "Still nothing. I looked in *spam* too.",
        "format": "markdown",
        "edited_at": "2026-06-14T08:05:00+00:00",
    });

    assert_edit_recorded(&app, "comment-edited", 200, ("lena", "comments/13"), body).await
}

#[laravel::test(app = create_recorded)]
async fn an_edit_of_a_comment_that_was_edited(app: Application) -> laravel::Result<()> {
    let body = json!({ "body": "It came!", "format": "plain", "edited_at": null });

    assert_edit_recorded(
        &app,
        "comment-refused-edit",
        409,
        ("lena", "comments/13"),
        body,
    )
    .await
}

#[test]
#[should_panic(expected = ".data.name: \"other.png\", recorded as \"search.png\"")]
fn another_answer_is_noticed() {
    let mut answer = recording("report-attachment");
    answer["data"]["name"] = "other.png".into();

    assert_recorded("report-attachment", &answer);
}
