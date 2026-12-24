use rmcp::model::{CallToolResult, Tool, ToolAnnotations};
use serde_json::{Value, json};

use super::arguments::{must, text};
use super::outcome::{asked_first, board, refused, sent};
use super::{Arguments, Refused, report_id, said, tool};
use crate::actions::prepared_replies::{self, NewReply, Problem};
use crate::actions::pull_requests::{self, PullRequestUrl, UnsafeUrl};
use crate::mcp::access::Agent;
use crate::mcp::reply_text;
use crate::models::{FeedbackItem, Status, Via};
use crate::settings::McpSettings;

pub const NAME: &str = "finish_report";

const OUTCOMES: [Status; 3] = [Status::Resolved, Status::Declined, Status::Closed];

struct Ending<'a> {
    outcome: Status,
    body: String,
    is_live: bool,
    pull_request: Option<PullRequestUrl>,
    commit: Option<&'a str>,
    replaces_approved: bool,
}

enum Done {
    Sent,
    Approved,
    Drafted,
}

pub fn definition() -> Tool {
    asked_first(tool(
        (NAME, "Finish Report"),
        "Prepare the reply that ends a report; a person approves it before the reporter sees it. The reply must be plain text with no links or addresses outside the app. File or package names written with a dot (config.json, Node.js) count as addresses and are refused, so write them another way.",
        json!({
            "id": report_id(),
            "reply": {
                "description": "The reply the reporter will read, in plain text.",
                "type": "string",
            },
            "outcome": {
                "description": "How the report ends. Use declined and closed only when the developer asked for them.",
                "default": Status::Resolved,
                "enum": OUTCOMES,
                "type": "string",
            },
            "live": {
                "description": "True when the change is already live for users; ignored for declined and closed.",
                "default": false,
                "type": "boolean",
            },
            "pr_url": {
                "description": "The https address of the pull request.",
                "type": "string",
            },
            "commit": {
                "description": "The commit, 40 or 64 lowercase hex characters.",
                "type": "string",
            },
            "replace": {
                "description": "True to replace a reply that is already approved.",
                "default": false,
                "type": "boolean",
            },
        }),
        &["id", "reply"],
        ToolAnnotations::new().destructive(true).open_world(false),
    ))
}

pub async fn run(
    arguments: &Arguments,
    agent: &Agent,
    may_send: bool,
) -> laravel::Result<CallToolResult> {
    let report = arguments.report().await?;
    let id = report.id;
    let ending = read(arguments)?;

    match finish(&report, agent, &ending, may_send).await {
        Ok(Done::Sent) => sent(&report).await,
        Ok(Done::Approved) => Ok(said(format!(
            "Reply approved and waiting on report {id}. It is sent when the fix is live: the developer presses \"Fix is live\" on the card, the release command runs after a deploy, or you call release_reply."
        ))),
        Ok(Done::Drafted) => Ok(said(format!(
            "Saved as a draft on report {id}: this key or this client cannot send. Tell the developer to review and send it from the board: {}",
            board(&report)?
        ))),
        Err(error) => Err(match error.downcast_ref::<Problem>() {
            Some(Problem::ApprovedExists) => Refused(format!(
                "Report {id} already has an approved reply waiting. Call release_reply when the fix is live, or pass replace: true to prepare another."
            ))
            .into(),
            _ => refused(error, &report).await,
        }),
    }
}

fn read(arguments: &Arguments) -> Result<Ending<'_>, Refused> {
    let reply = match arguments.0.get("reply") {
        None => return Err(must("reply", "must be present")),
        Some(Value::Null) => "",
        Some(value) => text("reply", value)?,
    };
    let outcome = arguments.choice("outcome")?.unwrap_or(Status::Resolved);
    if !OUTCOMES.contains(&outcome) {
        return Err(Refused("The selected outcome is invalid.".to_owned()));
    }
    let is_live = arguments.flag("live")?;
    let pull_request = arguments.text("pr_url")?;
    let commit = arguments
        .text("commit")?
        .filter(|commit| !commit.is_empty());
    if commit.is_some_and(|commit| !is_commit(commit)) {
        let problem = "The commit must be 40 or 64 lowercase hex characters.";
        return Err(Refused(problem.to_owned()));
    }
    let replaces_approved = arguments.flag("replace")?;

    let config = laravel::config();
    let longest = config.section::<McpSettings>().reply_max_chars;
    let body = reply_text::clean(reply);
    if let Some(problem) = reply_text::problem(&body, longest, &config.app.url) {
        return Err(Refused(problem));
    }
    let pull_request = pull_request
        .map(str::parse)
        .transpose()
        .map_err(|error: UnsafeUrl| Refused(error.to_string()))?;

    Ok(Ending {
        outcome,
        body,
        is_live,
        pull_request,
        commit,
        replaces_approved,
    })
}

fn is_commit(text: &str) -> bool {
    [40, 64].contains(&text.len())
        && text
            .bytes()
            .all(|byte| matches!(byte, b'0'..=b'9' | b'a'..=b'f'))
}

async fn finish(
    report: &FeedbackItem,
    agent: &Agent,
    ending: &Ending<'_>,
    may_send: bool,
) -> laravel::Result<Done> {
    if let Some(address) = &ending.pull_request {
        pull_requests::link(report.id, address).await?;
    }
    let reply = NewReply {
        outcome: ending.outcome,
        body: &ending.body,
        commit: ending.commit,
        replaces_approved: ending.replaces_approved,
    };
    let draft = prepared_replies::prepare(report.id, &agent.key, reply).await?;
    if !may_send {
        return Ok(Done::Drafted);
    }

    let seen = draft.fingerprint();
    let (owner, via) = (&agent.owner, Via::Terminal);
    let decided = if ending.is_live || ending.outcome != Status::Resolved {
        prepared_replies::send(&draft, owner, via, &seen)
            .await
            .map(|()| Done::Sent)
    } else {
        prepared_replies::approve(&draft, owner, via, &seen)
            .await
            .map(|()| Done::Approved)
    };

    // The person in the terminal didn't see what the reply is by now, so the board decides.
    match decided {
        Err(error) if is_for_the_board(&error) => Ok(Done::Drafted),
        decided => decided,
    }
}

fn is_for_the_board(error: &laravel::Error) -> bool {
    matches!(
        error.downcast_ref::<Problem>(),
        Some(Problem::ApproverGone | Problem::Changed | Problem::HasImage)
    )
}

#[cfg(test)]
mod tests {
    use laravel::Application;

    use super::*;
    use crate::mcp::testing::{Client, with_send};
    use crate::models::{
        AgentLevel, AuthorRole, FeedbackComment, FeedbackPreparedReply, PreparedReplyState,
    };

    #[laravel::test(app = with_send)]
    async fn a_client_that_asks_its_person_sends_for_the_owner_of_the_key(
        app: Application,
    ) -> laravel::Result<()> {
        let client = Client::new(&app, AgentLevel::Send).await?;
        let report = FeedbackItem::factory().create().await?;
        let ending = json!({ "id": report.id, "reply": "Fixed.", "live": true });

        client.trusted(NAME, ending).await;

        assert_eq!(report.fresh().await?.unwrap().status, Status::Resolved);
        let comment = FeedbackComment::query().first_or_fail().await?;
        assert_eq!(comment.author_id, Some(client.owner.id.clone()));
        assert_eq!(comment.author_role, AuthorRole::Developer);
        assert!(!comment.is_internal);
        let reply = FeedbackPreparedReply::query().first_or_fail().await?;
        assert_eq!(reply.state, PreparedReplyState::Sent);
        assert_eq!(reply.agent_key_id, Some(client.key.id));
        assert_eq!(reply.prepared_by_id, client.owner.id);
        assert_eq!(reply.approved_by_id, Some(client.owner.id.clone()));
        assert_eq!(reply.approved_via, Some(Via::Terminal));
        assert_eq!(reply.sent_via, Some(Via::Terminal));
        Ok(())
    }

    #[laravel::test(app = with_send)]
    async fn nothing_is_sent_without_the_level_and_the_client(
        app: Application,
    ) -> laravel::Result<()> {
        let sends = Client::new(&app, AgentLevel::Send).await?;
        let drafts = Client::new(&app, AgentLevel::Drafts).await?;

        for (client, is_trusted) in [(&sends, false), (&drafts, true), (&drafts, false)] {
            let report = FeedbackItem::factory().create().await?;
            let ending = json!({ "id": report.id, "reply": "Fixed.", "live": true });
            match is_trusted {
                true => client.trusted(NAME, ending).await,
                false => client.says(NAME, ending).await,
            };

            let reply = FeedbackPreparedReply::waiting_on(&report).await?.unwrap();
            assert_eq!(reply.state, PreparedReplyState::Draft);
            assert_eq!(report.fresh().await?.unwrap().status, Status::New);
        }
        assert_eq!(FeedbackComment::query().count().await?, 0);
        Ok(())
    }

    #[laravel::test(app = with_send)]
    async fn an_unsafe_address_prepares_nothing(app: Application) -> laravel::Result<()> {
        let client = Client::new(&app, AgentLevel::Send).await?;
        let report = FeedbackItem::factory().create().await?;

        client
            .trusted(
                NAME,
                json!({ "id": report.id, "reply": "Fixed.", "pr_url": "javascript:alert(1)" }),
            )
            .await;

        assert_eq!(FeedbackPreparedReply::query().count().await?, 0);
        assert_eq!(report.fresh().await?.unwrap().external_refs, None);
        Ok(())
    }

    #[test]
    fn a_reply_that_changed_meanwhile_waits_on_the_board() {
        for problem in [Problem::ApproverGone, Problem::Changed, Problem::HasImage] {
            assert!(is_for_the_board(&problem.into()));
        }
        for problem in [Problem::NotOpen, Problem::ApprovedExists] {
            assert!(!is_for_the_board(&problem.into()));
        }
    }
}
