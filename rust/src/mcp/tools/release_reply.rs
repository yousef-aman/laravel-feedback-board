use rmcp::model::{CallToolResult, Tool, ToolAnnotations};
use serde_json::json;

use super::outcome::{asked_first, board, refused, sent};
use super::{Arguments, Refused, report_id, tool};
use crate::actions::prepared_replies::{self, Problem};
use crate::models::{FeedbackPreparedReply, PreparedReplyState, Via};

pub const NAME: &str = "release_reply";

pub fn definition() -> Tool {
    asked_first(tool(
        (NAME, "Release Reply"),
        "Send the approved reply that is waiting on a report, once its fix is live. Call it only when the developer says the fix is live.",
        json!({ "id": report_id() }),
        &["id"],
        ToolAnnotations::new().destructive(true).open_world(false),
    ))
}

pub async fn run(arguments: &Arguments, may_send: bool) -> laravel::Result<CallToolResult> {
    let report = arguments.report().await?;
    let id = report.id;
    let board = board(&report)?;
    let reply = FeedbackPreparedReply::waiting_on(&report)
        .await?
        .ok_or_else(|| Refused(format!("Report {id} has no approved reply waiting.")))?;
    if reply.state == PreparedReplyState::Draft {
        Err(Refused(format!(
            "Report {id} has a draft that nobody approved yet. Tell the developer to review and send it from the board: {board}"
        )))?;
    }
    if !may_send {
        Err(Refused(format!(
            "This key or client cannot send replies. Tell the developer to press \"Fix is live\" on the card: {board}"
        )))?;
    }

    match prepared_replies::release(&reply, Via::Terminal).await {
        Ok(()) => sent(&report).await,
        Err(error) => Err(match error.downcast_ref::<Problem>() {
            Some(Problem::ApproverGone) => Refused(format!(
                "The person who approved the reply on report {id} can no longer manage the board, so it went back to a draft. Tell the developer to review and send it from the board: {board}"
            ))
            .into(),
            _ => refused(error, &report).await,
        }),
    }
}

#[cfg(test)]
mod tests {
    use laravel::{Application, storage};

    use super::*;
    use crate::factories::developer;
    use crate::mcp::testing::{Client, takes_the_board_from, with_send};
    use crate::models::{AgentLevel, FeedbackAttachment, FeedbackComment, FeedbackItem};

    #[laravel::test(app = with_send)]
    async fn a_reply_goes_out_as_its_approver_saw_it(app: Application) -> laravel::Result<()> {
        storage::fake("local")?
            .put("after.png", "a picture")
            .await?;
        let client = Client::new(&app, AgentLevel::Send).await?;
        let omar = developer().await?;
        let report = FeedbackItem::factory().create().await?;
        let reply = FeedbackPreparedReply::factory()
            .on(&report)
            .approved_by(&omar, Via::Board)
            .with_image("after.png")
            .create()
            .await?;

        client.trusted(NAME, json!({ "id": report.id })).await;

        let sent = reply.fresh().await?.unwrap();
        assert_eq!(sent.state, PreparedReplyState::Sent);
        assert_eq!(sent.approved_via, Some(Via::Board));
        assert_eq!(sent.sent_via, Some(Via::Terminal));
        let comment = FeedbackComment::query().first_or_fail().await?;
        assert_eq!(comment.body, reply.body);
        assert_eq!(comment.author_id, Some(omar.id));
        let file = FeedbackAttachment::query().first_or_fail().await?;
        assert_eq!(file.feedback_comment_id, Some(comment.id));
        Ok(())
    }

    #[laravel::test(app = with_send)]
    async fn an_approval_ends_with_the_rights_of_the_approver(
        app: Application,
    ) -> laravel::Result<()> {
        let client = Client::new(&app, AgentLevel::Send).await?;
        let omar = developer().await?;
        let report = FeedbackItem::factory().create().await?;
        let reply = FeedbackPreparedReply::factory()
            .on(&report)
            .approved_by(&omar, Via::Board)
            .create()
            .await?;
        takes_the_board_from(&omar).await?;

        let said = client.trusted(NAME, json!({ "id": report.id })).await;

        assert!(said.contains("can no longer manage the board"), "{said}");
        assert_eq!(
            reply.fresh().await?.unwrap().state,
            PreparedReplyState::Draft
        );
        assert_eq!(FeedbackComment::query().count().await?, 0);
        Ok(())
    }

    #[laravel::test(app = with_send)]
    async fn a_key_that_cannot_send_hears_what_the_card_offers(
        app: Application,
    ) -> laravel::Result<()> {
        let client = Client::new(&app, AgentLevel::Drafts).await?;
        let omar = developer().await?;
        let [nothing, draft, approved] = [
            FeedbackItem::factory().create().await?,
            FeedbackItem::factory().create().await?,
            FeedbackItem::factory().create().await?,
        ];
        let replies = FeedbackPreparedReply::factory();
        replies.on(&draft).create().await?;
        let replies = FeedbackPreparedReply::factory();
        replies
            .on(&approved)
            .approved_by(&omar, Via::Board)
            .create()
            .await?;

        for (report, answer) in [
            (&nothing, "has no approved reply waiting."),
            (
                &draft,
                "has a draft that nobody approved yet. Tell the developer to review and send it from the board: ",
            ),
            (
                &approved,
                "This key or client cannot send replies. Tell the developer to press \"Fix is live\" on the card: ",
            ),
        ] {
            let said = client.trusted(NAME, json!({ "id": report.id })).await;

            assert!(said.contains(answer), "{said}");
        }
        assert_eq!(FeedbackComment::query().count().await?, 0);
        Ok(())
    }
}
