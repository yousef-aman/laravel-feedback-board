use std::time::Duration;

use feedback_board::{FeedbackBoard, FeedbackCreated};
use laravel::config::mail::{Mail, MailerConfig};
use laravel::db::{self, col, values};
use laravel::http::client::Attachment;
use laravel::mail::{self, Email, MailFake, Message, SentMessage, Transport};
use laravel::model::{create, update};
use laravel::prelude::*;
use laravel::storage;
use laravel::testing::prelude::*;
use serde_json::Value;
use tokio::sync::Notify;
use tokio::time::timeout;

use crate::board::BOARD;
use crate::board::desk::Desk;
use crate::support::pictures::PNG;
use crate::support::{
    REPORTS, User, comment_by, configure, create, host, report, report_address, send_report,
    with_agents,
};

const DEVELOPERS: (&str, &str) = (
    "FEEDBACK_BOARD_DEVELOPER_EMAIL",
    "omar@app.test, dana@app.test,OMAR@app.test,",
);

fn with_addresses() -> Application {
    configure().with_envs([DEVELOPERS]).create()
}

fn with_an_address_of_its_own() -> Application {
    configure()
        .with_envs([DEVELOPERS, ("APP_URL", "https://acme.test/help/")])
        .create()
}

fn with_agents_and_addresses() -> Application {
    with_agents("drafts").with_envs([DEVELOPERS]).create()
}

fn without_mail() -> Application {
    configure()
        .with_envs([DEVELOPERS])
        .with_config(|config, _| config.section_mut::<feedback_board::Settings>().mail = false)
        .create()
}

#[derive(Debug, thiserror::Error)]
#[error("the mail server is down")]
struct ServerIsDown;

struct BrokenTransport;

impl Transport for BrokenTransport {
    async fn send(&self, _: &Email) -> laravel::Result<SentMessage> {
        Err(ServerIsDown.into())
    }
}

static LOGGED: Notify = Notify::const_new();

fn with_a_broken_mailer() -> Application {
    configure()
        .with_envs([DEVELOPERS, ("MAIL_MAILER", "broken")])
        .with_config(|config, _| {
            let mailer = MailerConfig::custom("broken");
            config.section_mut::<Mail>().add_mailer("broken", mailer);
        })
        .with_services(|app| {
            app.mail()
                .extend("broken", async |_, _| Ok(BrokenTransport));
        })
        // The framework writes what it reports to the log.
        .with_errors(|errors, _| {
            errors.report(|_: &ServerIsDown| LOGGED.notify_one());
        })
        .create()
}

fn with_its_own_template() -> Application {
    let base = concat!(env!("CARGO_MANIFEST_DIR"), "/tests/own-mail");

    configure()
        .with_envs([DEVELOPERS, ("APP_BASE_PATH", base)])
        .create()
}

fn with_its_own_texts() -> Application {
    host(FeedbackBoard::<User>::new().texts(laravel::embed!("tests/fixtures/lang"))).create()
}

fn with_named_developers() -> Application {
    host(
        FeedbackBoard::<User>::new()
            .notify_developers(|| User::query().filter(User::is_developer.eq(true)).get()),
    )
    .with_envs([DEVELOPERS])
    .create()
}

fn with_a_broken_list() -> Application {
    host(
        FeedbackBoard::<User>::new()
            .notify_developers(async || Err(laravel::Error::msg("no list"))),
    )
    .create()
}

// Whom each mail went to, and its subject.
fn sent(mail: &MailFake) -> Vec<(String, String)> {
    let mut sent: Vec<_> = mail
        .sent::<Message>()
        .iter()
        .map(|email| {
            assert_eq!(email.to().len(), 1);
            (email.to()[0].email().to_owned(), email.subject().to_owned())
        })
        .collect();
    sent.sort();

    sent
}

fn letter(to: &str, subject: &str) -> (String, String) {
    (to.to_owned(), subject.to_owned())
}

fn texts_of(mail: &MailFake, to: &str) -> (String, String) {
    let sent = mail.sent::<Message>();
    let email = sent.iter().find(|email| email.has_to(to)).unwrap();

    (
        email.html().unwrap().to_owned(),
        email.text().unwrap().to_owned(),
    )
}

async fn write(app: &Application, user: &User, address: String, body: Value) {
    app.post(address)
        .acting_as(user)
        .json(body)
        .await
        .assert_successful();
}

#[laravel::test(app = with_addresses)]
async fn a_new_report_goes_to_each_developer_once(app: Application) -> laravel::Result<()> {
    let lena = User::factory().create().await?;
    let mail = mail::fake();

    let id = &send_report(&app, &lena).await["id"];

    let subject = "New feedback: The button is gone";
    assert_eq!(
        sent(&mail),
        [
            letter("dana@app.test", subject),
            letter("omar@app.test", subject)
        ]
    );
    let (html, text) = texts_of(&mail, "omar@app.test");
    let link = format!("/feedback-board/feedback/board?report={id}");
    for part in [
        "A new report was submitted.",
        "The button is gone",
        "View report",
        "copy this link into your browser",
        &link,
        "Acme",
    ] {
        assert!(html.contains(part), "{part}");
        assert!(text.contains(part), "{part}");
    }
    assert!(!html.contains("dir=\"rtl\"") && !text.contains('<'));
    Ok(())
}

#[laravel::test(app = with_an_address_of_its_own)]
async fn a_link_has_the_address_of_the_application_and_not_of_the_request(
    app: Application,
) -> laravel::Result<()> {
    let lena = User::factory().create().await?;
    let omar = User::factory().developer().create().await?;
    let mail = mail::fake();
    let forged = async |address: &str, user: &User, body: Value| {
        let request = app.post(address).header("host", "evil.example");
        let answer = request.acting_as(user).json(body).await;
        answer.assert_successful();
        answer.json()["data"]["id"].as_i64()
    };

    let report_id = forged(REPORTS, &lena, report()).await.unwrap();
    let answer = json!({ "body": "Which one?", "internal": false });
    forged(
        &format!("{BOARD}/reports/{report_id}/comments"),
        &omar,
        answer,
    )
    .await;
    let from_requests = mail;
    let from_a_command = mail::fake();
    FeedbackCreated { report_id }.dispatch().await?;

    for (mail, to, page) in [
        (&from_requests, "dana@app.test", "feedback/board"),
        (&from_requests, &*lena.email, "feedback"),
        (&from_a_command, "dana@app.test", "feedback/board"),
    ] {
        let link = format!("https://acme.test/help/feedback-board/{page}?report={report_id}");
        let (html, text) = texts_of(mail, to);
        for part in [html, text] {
            assert!(part.contains(&link), "{part}");
            assert!(!part.contains("evil.example"), "{part}");
        }
    }
    Ok(())
}

#[laravel::test(app = with_named_developers)]
async fn the_application_names_its_developers(app: Application) -> laravel::Result<()> {
    let lena = User::factory().create().await?;
    create!(User::factory().developer() { email: "omar@acme.test", locale: Some("ar") }).await?;
    let mut dana =
        create!(User::factory().developer() { email: "dana@acme.test", locale: Some("../ar") })
            .await?;
    let mail = mail::fake();

    send_report(&app, &lena).await;

    assert_eq!(
        sent(&mail),
        [
            letter("dana@acme.test", "New feedback: The button is gone"),
            letter("omar@acme.test", "ملاحظة جديدة: The button is gone"),
        ]
    );

    // The language of the sender's page, for a person without one.
    let mail = mail::fake();
    update!(dana { locale: None }).await?;
    for user in [&dana, &lena] {
        let address = report_address(&app, user, "ar").await;
        write(&app, user, address, report()).await;
    }

    let subject = "ملاحظة جديدة: The button is gone";
    assert_eq!(
        sent(&mail),
        [
            letter("dana@acme.test", subject),
            letter("omar@acme.test", subject),
            letter("omar@acme.test", subject),
        ]
    );
    Ok(())
}

#[laravel::test(app = with_addresses)]
async fn a_reply_goes_to_the_other_side(app: Application) -> laravel::Result<()> {
    storage::fake("local")?;
    let desk = Desk::new(&app).await?;
    let address = format!("{REPORTS}/{}/replies", desk.report);

    let mail = mail::fake();
    write(
        &app,
        &desk.lena,
        address.clone(),
        json!({ "body": "It is back." }),
    )
    .await;
    let subject = "Reporter replied: The button is gone";
    assert_eq!(
        sent(&mail),
        [
            letter("dana@app.test", subject),
            letter("omar@app.test", subject)
        ]
    );
    let (_, text) = texts_of(&mail, "omar@app.test");
    let line = format!("The reporter replied on report #{}.", desk.report);
    assert!(text.contains(&line) && text.contains("It is back."));

    let mail = mail::fake();
    app.post(address)
        .acting_as(&desk.lena)
        .attach("file", Attachment::from_data(PNG, "after.png"))
        .await
        .assert_successful();
    let (_, text) = texts_of(&mail, "omar@app.test");
    assert!(text.contains("A reply with images was added."));

    let mail = mail::fake();
    desk.change(
        "/comments",
        json!({ "body": "Between us.", "internal": true }),
    )
    .await
    .assert_successful();
    mail.assert_nothing_sent();

    desk.change(
        "/comments",
        json!({ "body": "Which one?", "internal": false }),
    )
    .await
    .assert_successful();
    assert_eq!(
        sent(&mail),
        [letter(
            &desk.lena.email,
            "New reply on your feedback: The button is gone"
        )]
    );
    let (_, text) = texts_of(&mail, &desk.lena.email);
    assert!(text.contains("Which one?") && !text.contains("Between us."));
    assert!(text.contains(&format!("/feedback-board/feedback?report={}", desk.report)));
    Ok(())
}

#[laravel::test(app = with_addresses)]
async fn a_formatted_text_reads_without_its_signs(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    let body = "It is **fixed**. See ![x.png](image:none12345)";

    for (format, quote) in [("markdown", "It is fixed. See x.png"), ("plain", body)] {
        let mail = mail::fake();
        let reply = json!({ "body": body, "format": format, "internal": false });
        desk.change("/comments", reply).await.assert_successful();

        let (_, text) = texts_of(&mail, &desk.lena.email);
        assert!(text.contains(quote), "{text}");
    }
    let mail = mail::fake();
    write(
        &app,
        &desk.lena,
        format!("{REPORTS}/{}/replies", desk.report),
        json!({ "body": body, "format": "markdown" }),
    )
    .await;
    let (_, text) = texts_of(&mail, "omar@app.test");
    assert!(text.contains("It is fixed. See x.png"), "{text}");
    Ok(())
}

#[laravel::test(app = with_addresses)]
async fn nobody_is_written_to_about_an_edit_or_the_plan(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    let comment = comment_by(&desk.lena, "reporter", desk.report, false).await?;
    let mail = mail::fake();

    let text = json!({
        "title": "Save fails",
        "description": null,
        "body": "Now fixed.",
        "format": "plain",
        "edited_at": null,
    });
    for address in [
        format!("{REPORTS}/{}/edit", desk.report),
        format!("/feedback-board/api/v1/comments/{comment}/edit"),
    ] {
        write(&app, &desk.lena, address, text.clone()).await;
    }
    let team = app.get(format!("{BOARD}/team")).acting_as(&desk.omar);
    let member = team.await.json()["data"][0]["key"].clone();
    desk.add_checklist("Now", &["Ask"]).await;
    for (path, body) in [
        ("/due", json!({ "due_on": "2026-11-05" })),
        ("/members", json!({ "member": member, "on": true })),
    ] {
        desk.change(path, body).await.assert_ok();
    }

    mail.assert_nothing_sent();
    Ok(())
}

#[laravel::test(app = with_addresses)]
async fn the_reporter_hears_how_a_report_ended(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    let ask = "If the problem is still there, open the report and tell us.";

    for (from, to, expected) in [
        ("new", "in_review", None),
        ("in_review", "resolved", Some("Resolved")),
        ("resolved", "closed", None),
        ("closed", "declined", None),
        ("declined", "new", None),
        ("new", "closed", Some("Closed")),
        ("closed", "in_progress", None),
        ("in_progress", "declined", Some("Declined")),
        ("declined", "resolved", Some("Resolved")),
    ] {
        let mail = mail::fake();

        desk.change("/status", json!({ "status": to, "shown": from }))
            .await
            .assert_ok();

        let expected: Vec<_> = expected
            .map(|word| letter(&desk.lena.email, &format!("{word}: The button is gone")))
            .into_iter()
            .collect();
        assert_eq!(sent(&mail), expected, "{from} to {to}");
        if !expected.is_empty() {
            let (_, text) = texts_of(&mail, &desk.lena.email);
            assert!(text.contains(&format!("Your report was {to}.")));
            assert_eq!(text.contains(ask), to == "resolved");
        }
    }
    Ok(())
}

#[cfg_attr(not(feature = "mcp"), ignore = "only an agent prepares a reply")]
#[laravel::test(app = with_agents_and_addresses)]
async fn a_prepared_reply_is_one_mail(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    desk.prepare("Fixed. Please try again.").await?;
    let seen = &desk.open().await["prepared"]["fingerprint"];
    let mail = mail::fake();

    desk.change("/prepared/send", json!({ "fingerprint": seen }))
        .await
        .assert_ok();

    assert_eq!(
        sent(&mail),
        [letter(&desk.lena.email, "Resolved: The button is gone")]
    );
    let (_, text) = texts_of(&mail, &desk.lena.email);
    assert!(text.contains("Fixed. Please try again."));
    Ok(())
}

#[laravel::test(app = with_addresses)]
async fn only_not_fixed_is_news_for_the_developers(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    let now = laravel::now();

    for (fixed, count) in [(true, 0), (false, 2)] {
        db::table("feedback_items")
            .filter(col("id").eq(desk.report))
            .update(values! {
                status: "resolved",
                resolved_at: &now,
                reporter_answer: None::<String>,
            })
            .await?;
        let mail = mail::fake();
        let asked_at = now.timestamp().to_string();
        let mut body = json!({ "fixed": fixed, "asked_at": asked_at });
        if !fixed {
            body["note"] = json!("Still blank.");
        }

        write(
            &app,
            &desk.lena,
            format!("{REPORTS}/{}/answer", desk.report),
            body,
        )
        .await;

        assert_eq!(sent(&mail).len(), count, "{fixed}");
        if !fixed {
            assert_eq!(sent(&mail)[0].1, "Not fixed yet: The button is gone");
            let (_, text) = texts_of(&mail, "omar@app.test");
            assert!(text.contains("Still blank."));
        }
    }
    Ok(())
}

#[laravel::test(app = with_addresses)]
async fn nobody_gets_mail_about_what_they_did(app: Application) -> laravel::Result<()> {
    let omar = create!(User::factory().developer() { email: "Omar@App.test" }).await?;
    let mail = mail::fake();

    let id = send_report(&app, &omar).await["id"].clone();
    let address = format!("{BOARD}/reports/{id}");
    for (path, body) in [
        ("comments", json!({ "body": "Mine.", "internal": false })),
        ("status", json!({ "status": "resolved", "shown": "new" })),
    ] {
        write(&app, &omar, format!("{address}/{path}"), body).await;
    }

    assert_eq!(
        sent(&mail),
        [letter("dana@app.test", "New feedback: The button is gone")]
    );
    Ok(())
}

#[laravel::test(app = create)]
async fn a_report_without_a_reachable_reporter_works_on(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    let nameless = create!(User::factory() { email: "" }).await?;
    let mail = mail::fake();

    for reporter in [
        Some(nameless.id.to_string()),
        Some("999999".to_owned()),
        None,
    ] {
        db::table("feedback_items")
            .filter(col("id").eq(desk.report))
            .update(values! {
                reporter_type: reporter.as_ref().map(|_| "user"),
                reporter_id: &reporter,
                status: "new",
            })
            .await?;

        desk.change(
            "/comments",
            json!({ "body": "Which one?", "internal": false }),
        )
        .await
        .assert_successful();
        desk.change("/status", json!({ "status": "resolved", "shown": "new" }))
            .await
            .assert_ok();
    }

    mail.assert_nothing_sent();
    Ok(())
}

#[laravel::test(app = with_addresses)]
async fn what_someone_wrote_is_only_text(app: Application) -> laravel::Result<()> {
    let lena = User::factory().create().await?;
    let mail = mail::fake();
    let mut body = report();
    body["title"] = json!("<b>Bold</b>\n[link](https://evil.test) & {{ 7 * 7 }}");

    write(&app, &lena, REPORTS.to_owned(), body).await;

    let (html, text) = texts_of(&mail, "omar@app.test");
    assert!(html.contains("&lt;b&gt;Bold"), "{html}");
    assert!(!html.contains("<b>") && !html.contains("href=\"https://evil.test"));
    assert!(
        text.contains("[link](https://evil.test) & {{ 7 * 7 }}"),
        "{text}"
    );
    assert_eq!(
        sent(&mail)[0].1,
        "New feedback: <b>Bold</b> [link](https://evil.test) & {{ 7 * 7 }}"
    );
    Ok(())
}

#[laravel::test(app = create)]
async fn an_arabic_mail_reads_from_right_to_left(app: Application) -> laravel::Result<()> {
    let mut desk = Desk::new(&app).await?;
    let lena = &mut desk.lena;
    update!(lena { locale: Some("ar") }).await?;
    let mail = mail::fake();

    desk.change(
        "/comments",
        json!({ "body": "One\nTwo", "internal": false }),
    )
    .await
    .assert_successful();

    assert_eq!(
        sent(&mail),
        [letter(
            &desk.lena.email,
            "رد جديد على ملاحظتك: The button is gone"
        )]
    );
    let (html, text) = texts_of(&mail, &desk.lena.email);
    for part in [
        "lang=\"ar\"",
        "dir=\"rtl\" style=\"text-align: right;\"",
        ".header, .footer { direction: rtl; text-align: right; }",
        "مرحبًا!",
        "عرض البلاغ",
        "&#8296;One&#8297;<br>&#8296;Two&#8297;",
    ] {
        assert!(html.contains(part), "{part} in {html}");
    }
    assert!(text.contains("مع التحية،"));
    Ok(())
}

#[laravel::test(app = with_addresses)]
async fn a_card_shows_the_report(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    let mail = mail::fake();
    write(
        &app,
        &desk.lena,
        format!("{REPORTS}/{}/replies", desk.report),
        json!({ "body": "One\n\nTwo" }),
    )
    .await;
    desk.change("/status", json!({ "status": "declined", "shown": "new" }))
        .await
        .assert_ok();

    let (html, text) = texts_of(&mail, "omar@app.test");
    let facts = format!(
        "#{} · Bug · \u{2068}{}\u{2069}",
        desk.report, desk.lena.name
    );
    let marked = |text: &str| {
        text.replace("&#8296;", "\u{2068}")
            .replace("&#8297;", "\u{2069}")
    };
    assert!(marked(&html).contains(&facts), "{html}");
    assert!(html.contains("background-color: #e4e4e7; color: #3f3f46;\">New</span>"));
    assert!(html.contains("&#8296;One&#8297;<br><br>&#8296;Two&#8297;"));
    assert!(text.contains(&format!("{facts} · New")), "{text}");

    // The reporter knows who they are.
    let (html, text) = texts_of(&mail, &desk.lena.email);
    assert!(html.contains("background-color: #fee2e2; color: #991b1b;\">Declined</span>"));
    assert!(text.contains(&format!("#{} · Bug · Declined", desk.report)));
    assert!(!html.contains(&desk.lena.name) && !html.contains("class=\"quote\""));
    Ok(())
}

#[laravel::test(app = with_its_own_texts)]
async fn any_text_can_name_the_report_and_the_reader(app: Application) -> laravel::Result<()> {
    let mut desk = Desk::new(&app).await?;
    let lena = &mut desk.lena;
    update!(lena { locale: Some("eo") }).await?;
    let mail = mail::fake();

    desk.change("/comments", json!({ "body": "Fixed.", "internal": false }))
        .await
        .assert_successful();

    let (id, name) = (desk.report, &desk.lena.name);
    let subject = format!("[Acme #{id}] The button is gone");
    assert_eq!(sent(&mail), [letter(&desk.lena.email, &subject)]);
    let (_, text) = texts_of(&mail, &desk.lena.email);
    for part in [
        format!("Saluton {name}"),
        format!("Bug de {name} estas New"),
        format!("Vidi #{id}"),
        format!("If the “Vidi #{id}” button does not work"),
    ] {
        assert!(text.contains(&part), "{part} in {text}");
    }
    Ok(())
}

#[laravel::test(app = without_mail)]
async fn the_mail_can_be_off(app: Application) -> laravel::Result<()> {
    let mail = mail::fake();

    send_report(&app, &User::factory().create().await?).await;

    mail.assert_nothing_sent();
    Ok(())
}

#[laravel::test(app = with_a_broken_list)]
async fn a_list_that_fails_stops_no_report(app: Application) -> laravel::Result<()> {
    send_report(&app, &User::factory().create().await?).await;
    Ok(())
}

#[laravel::test(app = with_a_broken_mailer)]
async fn a_mail_that_fails_is_logged_and_stops_no_report(app: Application) -> laravel::Result<()> {
    send_report(&app, &User::factory().create().await?).await;

    timeout(Duration::from_secs(5), LOGGED.notified())
        .await
        .expect("nothing was logged");
    app.assert_database_count("feedback_items", 1).await;
    Ok(())
}

#[laravel::test(app = with_its_own_template)]
async fn an_application_replaces_the_template(app: Application) -> laravel::Result<()> {
    let lena = User::factory().create().await?;
    let mail = mail::fake();
    let mut body = report();
    body["description"] = json!("Since this morning.");

    write(&app, &lena, REPORTS.to_owned(), body).await;

    let (html, text) = texts_of(&mail, "omar@app.test");
    let line = "Acme says to omar@app.test: A new report was submitted. new, bug, new: \
                The button is gone. Since this morning.";
    assert!(html.contains(line), "{html}");
    assert!(text.contains(line), "{text}");
    Ok(())
}
