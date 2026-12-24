use std::time::Duration;

use feedback_board::{FeedbackReplied, FeedbackStatusChanged};
use laravel::cache;
use laravel::db::{self, col, values};
use laravel::event;
use laravel::testing::TestResponse;
use laravel::testing::prelude::*;
use serde_json::Value;

use super::BOARD;
use super::desk::Desk;
use crate::support::{User, create, with_agents};

const ACTIONS: [&str; 4] = ["send", "approve", "edit", "discard"];

fn create_with_agents() -> Application {
    with_agents("drafts").create()
}

async fn decide(desk: &Desk<'_>, user: &User, action: &str, seen: &Value) -> TestResponse {
    let mut body = json!({ "fingerprint": seen });
    if action == "edit" {
        body["body"] = json!("  Fixed. Please try again.\n");
    }

    desk.app
        .post(desk.address(&format!("/prepared/{action}")))
        .acting_as(user)
        .json(body)
        .await
}

async fn seen(desk: &Desk<'_>) -> Value {
    desk.open().await["prepared"]["fingerprint"].clone()
}

#[track_caller]
fn assert_refused(answer: &TestResponse, code: &str, message: &str) -> Value {
    let refusal = answer.assert_status(409).json();
    assert_eq!(refusal["code"], code);
    assert_eq!(refusal["message"], message);

    refusal["data"].clone()
}

const GONE: &str = "This reply is no longer waiting.";
const CHANGED: &str = "This reply changed since it was shown. Review it again.";
const BUSY: &str = "Another change to this reply is in progress. Try again in a moment.";

#[laravel::test(app = create_with_agents)]
async fn to_send_a_reply_ends_the_report(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    desk.prepare("Fixed.").await?;
    let events = event::fake();

    let answer = decide(&desk, &desk.omar, "send", &seen(&desk).await).await;

    answer.assert_ok();
    let report = &answer.json()["data"];
    assert_eq!(report["status"], "resolved");
    assert_eq!(report["prepared"], json!(null));
    let feed = report["feed"].as_array().unwrap();
    let comment = feed
        .iter()
        .find(|entry| entry["kind"] == "comment")
        .unwrap();
    assert_eq!(comment["body"], "Fixed.");
    assert_eq!(comment["name"], "Omar");
    assert_eq!(
        comment["written_by"],
        json!({ "name": "Dana", "key": "laptop" })
    );
    // One message to the reporter, about both.
    let id = comment["id"].as_i64();
    events.assert_dispatched_times::<FeedbackStatusChanged>(1);
    events.assert_dispatched_where::<FeedbackStatusChanged>(move |event| event.reply_id == id);
    Ok(())
}

#[laravel::test(app = create_with_agents)]
async fn an_approved_reply_waits_for_the_fix(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    desk.prepare("Fixed.").await?;
    let events = event::fake();

    let answer = decide(&desk, &desk.omar, "approve", &seen(&desk).await).await;

    answer.assert_ok();
    let report = &answer.json()["data"];
    assert_eq!(report["status"], "in_progress");
    assert_eq!(report["prepared"]["state"], "approved");
    assert_eq!(report["prepared"]["approved_by"], "Omar");
    events.assert_not_dispatched::<FeedbackReplied>();
    Ok(())
}

#[laravel::test(app = create_with_agents)]
async fn a_developer_changes_the_words_or_throws_them_away(
    app: Application,
) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    desk.prepare("Fxied.").await?;
    let first = seen(&desk).await;

    let edited = decide(&desk, &desk.omar, "edit", &first).await;

    edited.assert_ok();
    let reply = &edited.json()["data"]["prepared"];
    assert_eq!(reply["body"], "Fixed. Please try again.");
    assert_eq!(reply["state"], "draft");
    assert_ne!(reply["fingerprint"], first);

    let discarded = decide(&desk, &desk.omar, "discard", &reply["fingerprint"]).await;

    discarded.assert_ok();
    let report = &discarded.json()["data"];
    assert_eq!(report["prepared"], json!(null));
    assert_eq!(report["status"], "new");
    app.assert_database_empty("feedback_comments").await;
    Ok(())
}

#[laravel::test(app = create_with_agents)]
async fn a_decision_names_the_reply_that_was_shown(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    desk.prepare("Fixed.").await?;

    for action in ACTIONS {
        for fingerprint in [json!(null), json!(["seen"])] {
            decide(&desk, &desk.omar, action, &fingerprint)
                .await
                .assert_invalid(&["fingerprint"]);
        }
    }

    app.assert_database_has("feedback_prepared_replies", json!({ "state": "draft" }))
        .await;
    Ok(())
}

#[laravel::test(app = create_with_agents)]
async fn the_new_words_have_the_length_of_a_prepared_reply(
    app: Application,
) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    desk.prepare("Fixed.").await?;
    let seen = seen(&desk).await;
    let edit = async |body: Value| {
        desk.change(
            "/prepared/edit",
            json!({ "fingerprint": seen, "body": body }),
        )
        .await
    };

    for body in [
        json!(null),
        json!("  "),
        json!(["Fixed."]),
        json!("a".repeat(2001)),
        json!("a\0b"),
    ] {
        edit(body).await.assert_invalid(&["body"]);
    }
    assert_eq!(desk.open().await["prepared"]["body"], "Fixed.");

    edit(json!("😀".repeat(2000))).await.assert_ok();
    Ok(())
}

#[laravel::test(app = create_with_agents)]
async fn a_reply_that_a_colleague_sent_is_gone(app: Application) -> laravel::Result<()> {
    for action in ACTIONS {
        let desk = Desk::new(&app).await?;
        desk.prepare("Fixed.").await?;
        let seen = seen(&desk).await;
        decide(&desk, &desk.dana, "send", &seen).await.assert_ok();

        let refused = decide(&desk, &desk.omar, action, &seen).await;

        let report = assert_refused(&refused, "gone", GONE);
        assert_eq!(report["status"], "resolved", "{action}");
        assert_eq!(report["prepared"], json!(null), "{action}");
        assert_eq!(report["feed"].as_array().unwrap().len(), 3, "{action}");
    }
    Ok(())
}

#[laravel::test(app = create_with_agents)]
async fn a_reply_that_a_colleague_changed_is_read_again_first(
    app: Application,
) -> laravel::Result<()> {
    for action in ACTIONS {
        let desk = Desk::new(&app).await?;
        desk.prepare("Fxied.").await?;
        let seen = seen(&desk).await;
        decide(&desk, &desk.dana, "edit", &seen).await.assert_ok();

        let refused = decide(&desk, &desk.omar, action, &seen).await;

        let report = assert_refused(&refused, "changed", CHANGED);
        assert_eq!(report["status"], "new", "{action}");
        assert_eq!(report["prepared"]["body"], "Fixed. Please try again.");

        // The refusal showed the new one.
        decide(
            &desk,
            &desk.omar,
            action,
            &report["prepared"]["fingerprint"],
        )
        .await
        .assert_ok();
    }
    Ok(())
}

#[laravel::test(app = create_with_agents)]
async fn a_finished_report_has_no_reply_to_decide_about(app: Application) -> laravel::Result<()> {
    for action in ACTIONS {
        let desk = Desk::new(&app).await?;
        desk.prepare("Fixed.").await?;
        let seen = seen(&desk).await;
        desk.finish().await?;

        let refused = decide(&desk, &desk.omar, action, &seen).await;

        assert_eq!(
            assert_refused(&refused, "gone", GONE)["status"],
            "closed",
            "{action}"
        );
    }

    app.assert_database_empty("feedback_comments").await;
    Ok(())
}

#[laravel::test(app = create)]
async fn no_reply_waits_while_agents_prepare_none(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    desk.prepare("Fixed.").await?;

    for action in ACTIONS {
        let refused = decide(&desk, &desk.omar, action, &json!("seen")).await;

        assert_refused(&refused, "gone", GONE);
    }

    app.assert_database_has("feedback_prepared_replies", json!({ "state": "draft" }))
        .await;
    Ok(())
}

#[laravel::test(app = create_with_agents)]
async fn whoever_comes_during_another_change_tries_again(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    desk.prepare("Fixed.").await?;
    let seen = seen(&desk).await;
    let lock = cache::lock(
        &format!("feedback-board:prepared:{}", desk.report),
        60.seconds(),
    )?;
    assert!(lock.acquire().await?);

    let close = json!({ "report": desk.report, "status": "closed", "shown": "new" });
    let (send, approve, edit, discard, status, card) = tokio::join!(
        decide(&desk, &desk.omar, "send", &seen),
        decide(&desk, &desk.omar, "approve", &seen),
        decide(&desk, &desk.omar, "edit", &seen),
        decide(&desk, &desk.omar, "discard", &seen),
        desk.change("/status", json!({ "status": "closed", "shown": "new" })),
        app.post(format!("{BOARD}/moves"))
            .acting_as(&desk.omar)
            .json(close),
    );

    for refused in [send, approve, edit, discard, status] {
        let report = assert_refused(&refused, "busy", BUSY);
        assert_eq!(report["status"], "new");
        assert_eq!(report["prepared"]["fingerprint"], seen);
    }
    let board = assert_refused(&card, "busy", "Try again in a moment.");
    assert_eq!(board["reports"][0]["status"], "new");
    assert_eq!(board["reports"][0]["prepared"], true);
    Ok(())
}

#[laravel::test(app = create_with_agents)]
async fn whoever_is_no_developer_any_more_sends_nothing(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    desk.prepare("Fixed.").await?;
    let seen = seen(&desk).await;
    let lock = cache::lock(
        &format!("feedback-board:prepared:{}", desk.report),
        60.seconds(),
    )?;
    assert!(lock.acquire().await?);
    let set_developer = async |is_developer: bool| {
        db::table("users")
            .filter(col("id").eq(desk.omar.id))
            .update(values! { is_developer: is_developer })
            .await
    };

    let (refused, changed) = tokio::join!(decide(&desk, &desk.omar, "send", &seen), async {
        // The request was let in, and waits for its turn.
        tokio::time::sleep(Duration::from_millis(300)).await;
        set_developer(false).await?;
        lock.release().await
    });
    changed?;

    let report = assert_refused(
        &refused,
        "approver_gone",
        "The person who approved this reply is no longer a developer. Review it again.",
    );
    assert_eq!(report["status"], "new");
    assert_eq!(report["prepared"]["state"], "draft");
    app.assert_database_empty("feedback_comments").await;
    Ok(())
}

#[laravel::test(app = create_with_agents)]
async fn a_reply_that_two_developers_send_at_once_is_sent_once(
    app: Application,
) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    desk.prepare("Fixed.").await?;
    let seen = seen(&desk).await;
    let events = event::fake();

    let (first, second) = tokio::join!(
        decide(&desk, &desk.omar, "send", &seen),
        decide(&desk, &desk.dana, "send", &seen),
    );

    let (sent, refused) = match first.status().is_success() {
        true => (first, second),
        false => (second, first),
    };
    sent.assert_ok();
    assert_refused(&refused, "gone", GONE);
    app.assert_database_count("feedback_comments", 1).await;
    events.assert_dispatched_times::<FeedbackStatusChanged>(1);
    Ok(())
}
