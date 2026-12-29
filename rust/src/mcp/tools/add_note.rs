use rmcp::model::{CallToolResult, Tool, ToolAnnotations};
use serde_json::json;

use super::arguments::{must, text};
use super::{Arguments, report_id, said, tool};
use crate::actions::comments::{self, NewComment};
use crate::mcp::access::Agent;
use crate::models::{AuthorRole, TextFormat};

pub const NAME: &str = "add_note";

const LONGEST: usize = 10_000;

pub fn definition() -> Tool {
    tool(
        (NAME, "Add Note"),
        "Write an internal note on a report; only the app's developers see it.",
        json!({
            "id": report_id(),
            "body": {
                "description": "The note text.",
                "minLength": 1,
                "maxLength": LONGEST,
                "type": "string",
            },
        }),
        &["id", "body"],
        ToolAnnotations::new().destructive(false),
    )
}

pub async fn run(arguments: &Arguments, agent: &Agent) -> laravel::Result<CallToolResult> {
    let report = arguments.report().await?;
    let body = text("body", arguments.required("body")?)?;
    if body.chars().count() > LONGEST {
        let rule = format!("must not be greater than {LONGEST} characters");
        return Err(must("body", &rule).into());
    }
    // PostgreSQL can't store this character.
    if body.contains('\0') {
        return Err(must("body", "format is invalid").into());
    }
    let note = comments::add(NewComment {
        report_id: report.id,
        author: &agent.owner,
        role: AuthorRole::Ai,
        body,
        format: TextFormat::Plain,
        is_internal: true,
    })
    .await?;

    Ok(said(format!(
        "Note {} added to report {}.",
        note.id, report.id
    )))
}

#[cfg(test)]
mod tests {
    use laravel::Application;

    use super::*;
    use crate::mcp::testing::{Client, with_send};
    use crate::models::{AgentLevel, FeedbackComment, FeedbackItem};

    #[laravel::test(app = with_send)]
    async fn a_note_is_for_the_team_and_by_the_owner_of_the_key(
        app: Application,
    ) -> laravel::Result<()> {
        let client = Client::new(&app, AgentLevel::Notes).await?;
        let report = FeedbackItem::factory().create().await?;
        let longest = "é".repeat(LONGEST);

        let said = client
            .says(NAME, json!({ "id": report.id, "body": longest }))
            .await;

        let note = FeedbackComment::query().first_or_fail().await?;
        assert_eq!(
            said,
            format!("Note {} added to report {}.", note.id, report.id)
        );
        assert_eq!(note.body, longest);
        assert!(note.is_internal);
        assert_eq!(note.author_role, AuthorRole::Ai);
        assert_eq!(note.author_type, Some(client.owner.kind.clone()));
        assert_eq!(note.author_id, Some(client.owner.id.clone()));

        for body in [format!("{longest}é"), "a\0b".to_owned()] {
            let refused = client
                .call(NAME, json!({ "id": report.id, "body": body }))
                .await;
            assert_eq!(refused["isError"], true);
        }
        assert_eq!(FeedbackComment::query().count().await?, 1);
        Ok(())
    }
}
