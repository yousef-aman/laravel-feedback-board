use std::collections::HashSet;

use laravel::event::{Event, listener};
use laravel::mail::{self, Message};
use laravel::prelude::*;
use laravel::{lang, resolve, url};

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
    quote: Option<&'a str>,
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
            quote: Some(&report.title),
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
            quote: Some(&comment.body),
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
            quote: reply.as_ref().map(|reply| reply.body.as_str()),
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
            quote: note.as_ref().map(|note| note.body.as_str()),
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
                .filter(|email| done.insert(email.to_lowercase()))
            else {
                continue;
            };
            let locale = reader.locale.unwrap_or_else(lang::locale);
            let message = self.message(&texts.words(&locale))?;
            // One wrong address must not cost the others their mail.
            if let Err(error) = mail::to(email).locale(locale).send_background(message) {
                laravel::report(error);
            }
        }

        Ok(())
    }

    fn message(&self, words: &Words) -> laravel::Result<Message> {
        let text = |name: &str| words.get(&format!("mail.{name}")).to_owned();
        let id = self.report.id.to_string();
        let line = words.fill(&format!("mail.{}_line", self.kind), &[("id", &id)]);
        let subject = words.fill(
            &format!("mail.{}_subject", self.kind),
            &[("title", &one_line(&self.report.title))],
        );
        let quote = self.quote.map(str::trim).map(|quote| match quote {
            "" => vec![text("reply_images")],
            quote => quote.lines().map(ToOwned::to_owned).collect(),
        });
        let ask = (self.kind == "resolved").then(|| text("resolved_ask"));
        let button = text("view_report");
        let link_help = words.fill("mail.link_help", &[("action", &button)]);

        Ok(Message::new().subject(subject).view(view(
            "feedback-board::mail",
            data! {
                "dir" => words.get("dir"),
                "greeting" => text("greeting"),
                line,
                quote,
                ask,
                button,
                "url" => self.link()?,
                link_help,
                "salutation" => text("salutation"),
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
