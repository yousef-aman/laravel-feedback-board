use std::borrow::Cow;
use std::collections::HashSet;

use laravel::event::{Event, listener};
use laravel::mail::{self, Message};
use laravel::prelude::*;
use laravel::{lang, resolve, url};
use serde_json::json;

use crate::directory::{self, Directory};
use crate::events::{FeedbackCreated, FeedbackReopened, FeedbackReplied, FeedbackStatusChanged};
use crate::models::{AuthorRole, FeedbackComment, FeedbackItem, Status};
use crate::names::Someone;
use crate::pages;
use crate::person::Person;
use crate::settings::Settings;
use crate::texts::{Texts, Words};

// What a mail says, and to whom. Its texts are named after `kind`.
struct Letter<'a> {
    kind: &'static str,
    audience: Audience,
    report: &'a FeedbackItem,
    // What someone wrote. A reply can be only pictures, and is empty then.
    quote: Option<Cow<'a, str>>,
}

#[derive(Clone, Copy, PartialEq, Eq)]
enum Audience {
    Reporter,
    Developers,
}

#[listener]
async fn a_report_was_sent(event: Event<FeedbackCreated>) {
    attempt(async {
        let report = report(event.report_id).await?;

        Letter {
            kind: "new",
            audience: Audience::Developers,
            report: &report,
            quote: None,
        }
        .send(reporter_of(&report))
        .await
    })
    .await;
}

#[listener]
async fn a_report_was_answered(event: Event<FeedbackReplied>) {
    if event.is_internal || event.is_quiet {
        return;
    }

    attempt(async {
        let report = report(event.report_id).await?;
        let Some(comment) = public_comment(Some(event.comment_id)).await? else {
            return Ok(());
        };
        let (kind, audience) = match comment.author_role {
            AuthorRole::Reporter => ("reporter_reply", Audience::Developers),
            AuthorRole::Developer | AuthorRole::Ai => ("reply", Audience::Reporter),
        };

        Letter {
            kind,
            audience,
            report: &report,
            quote: Some(comment.plain_body()),
        }
        .send(comment.author())
        .await
    })
    .await;
}

#[listener]
async fn a_report_was_finished(event: Event<FeedbackStatusChanged>) {
    let kind = match event.to {
        Status::Resolved => "resolved",
        // A report that was finished before is only filed away.
        Status::Closed if event.from.is_open() => "closed",
        Status::Declined if event.from.is_open() => "declined",
        _ => return,
    };

    attempt(async {
        let report = report(event.report_id).await?;
        let reply = public_comment(event.comment_id).await?;
        let settings = laravel::config();
        let user_type = &settings.section::<Settings>().user_type;

        Letter {
            kind,
            audience: Audience::Reporter,
            report: &report,
            quote: reply.as_ref().map(FeedbackComment::plain_body),
        }
        .send((Some(user_type), Some(&event.actor_id)))
        .await
    })
    .await;
}

#[listener]
async fn a_report_was_reopened(event: Event<FeedbackReopened>) {
    attempt(async {
        let report = report(event.report_id).await?;
        let note = public_comment(event.comment_id).await?;

        Letter {
            kind: "reopened",
            audience: Audience::Developers,
            report: &report,
            quote: note.as_ref().map(FeedbackComment::plain_body),
        }
        .send(reporter_of(&report))
        .await
    })
    .await;
}

// The change is saved, and an error would tell its author that it isn't.
async fn attempt(work: impl Future<Output = laravel::Result<()>>) {
    if laravel::config().section::<Settings>().mail
        && let Err(error) = work.await
    {
        laravel::report(error);
    }
}

async fn report(id: i64) -> laravel::Result<FeedbackItem> {
    FeedbackItem::query()
        .use_write_connection()
        .find_or_fail(id)
        .await
}

async fn public_comment(id: Option<i64>) -> laravel::Result<Option<FeedbackComment>> {
    let Some(id) = id else { return Ok(None) };

    FeedbackComment::query()
        .use_write_connection()
        .filter(FeedbackComment::is_public())
        .find(id)
        .await
}

fn reporter_of(report: &FeedbackItem) -> Someone<'_> {
    (
        report.reporter_type.as_deref(),
        report.reporter_id.as_deref(),
    )
}

async fn person((kind, id): Someone<'_>) -> laravel::Result<Option<Person>> {
    let Some((kind, id)) = kind.zip(id) else {
        return Ok(None);
    };

    Ok(directory::find(kind, id).await?.map(|user| user.person))
}

impl Letter<'_> {
    // Not to the person who did it, and once to an address.
    async fn send(&self, author: Someone<'_>) -> laravel::Result<()> {
        let readers = match self.audience {
            Audience::Reporter => person(reporter_of(self.report))
                .await?
                .into_iter()
                .collect(),
            Audience::Developers => resolve::<dyn Directory>().await?.developers().await?,
        };
        if readers.iter().all(|reader| reader.email.is_none()) {
            return Ok(());
        }

        let author = person(author).await?.and_then(|author| author.email);
        let mut done: HashSet<String> = author.iter().map(|email| email.to_lowercase()).collect();
        let texts = resolve::<Texts>().await?;
        for reader in readers {
            let Some(email) = reader
                .email
                .as_deref()
                .filter(|email| done.insert(email.to_lowercase()))
            else {
                continue;
            };
            let locale = reader.locale.clone().unwrap_or_else(lang::locale);
            let name = reader.label().unwrap_or_default();
            let message = self.message(&texts.words(&locale), name)?;
            // One wrong address must not cost the others their mail.
            if let Err(error) = mail::to(email).locale(locale).send_background(message) {
                laravel::report(error);
            }
        }

        Ok(())
    }

    fn message(&self, words: &Words, name: &str) -> laravel::Result<Message> {
        let report = self.report;
        let id = report.id.to_string();
        let title = one_line(&report.title);
        let type_label = words.get(&format!("type.{}", report.r#type.name()));
        let status_label = words.get(&format!("status.{}", report.status.name()));
        let reporter = one_line(report.reporter_label().unwrap_or_default());
        let name = one_line(name);
        let config = laravel::config();
        // Any text of a mail can use them.
        let mut values = vec![
            ("id", id.as_str()),
            ("title", &title),
            ("type", type_label),
            ("status", status_label),
            ("reporter", &reporter),
            ("name", &name),
            ("app", &config.app.name),
        ];
        let text = |name: &str| words.fill(&format!("mail.{name}"), &values);

        let subject = text(&format!("{}_subject", self.kind));
        let line = text(&format!("{}_line", self.kind));
        let greeting = text("greeting");
        let salutation = text("salutation");
        let button = text("view_report");
        let quote = self.quote.as_deref().map(str::trim);
        let mut after = Vec::new();
        if quote == Some("") {
            after.push(text("reply_images"));
        }
        if self.kind == "resolved" {
            after.push(text("resolved_ask"));
        }
        values.push(("action", &button));
        let link_help = words.fill("mail.link_help", &values);

        Ok(Message::new().subject(subject).view(view(
            "feedback-board::mail",
            data! {
                "dir" => words.get("dir"),
                "kind" => self.kind,
                name,
                greeting,
                line,
                "report" => json!({
                    "id": report.id,
                    "title": title,
                    "description": report.plain_description(),
                    "type": report.r#type,
                    "type_label": type_label,
                    "status": report.status,
                    "status_label": status_label,
                    "reporter": (self.audience == Audience::Developers).then_some(&reporter),
                }),
                "quote" => quote.unwrap_or_default().lines().map(str::trim).collect::<Vec<_>>(),
                after,
                button,
                "url" => self.link()?,
                link_help,
                salutation,
            },
        )))
    }

    // A request can name any host, and the link is for someone else.
    fn link(&self) -> laravel::Result<String> {
        let query = [("report", self.report.id)];
        let link = match self.audience {
            Audience::Reporter => route!(pages::reports, query)?,
            Audience::Developers => route!(pages::board, query)?,
        };
        let path = link.trim_start_matches(&url::to(""));

        Ok(format!(
            "{}{path}",
            laravel::config().app.url.trim_end_matches('/')
        ))
    }
}

// A subject with a line break or a control character is refused.
fn one_line(text: &str) -> String {
    let words: Vec<&str> = text
        .split(|character: char| character.is_whitespace() || character.is_control())
        .filter(|word| !word.is_empty())
        .collect();

    words.join(" ")
}
