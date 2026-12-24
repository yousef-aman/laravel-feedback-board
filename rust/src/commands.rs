mod agent_key;

use laravel::console::{Console, command};

use crate::actions::prepared_replies::{self, Problem};
use crate::actions::{count_reports_of, forget_reporter};
use crate::deployed;
use crate::models::{FeedbackItem, FeedbackPreparedReply, PreparedReplyState, Status, Via};
use crate::settings::{McpOutcomes, McpSettings};

/// Remove a person from the reports they sent and delete the files they attached
#[command("feedback-board:forget-reporter")]
async fn forget(
    /// The reporter's ID, also after the account is deleted
    user: String,
    /// Do not ask first
    #[arg(long)]
    force: bool,
    console: &mut Console,
) -> laravel::Result<u8> {
    let count = count_reports_of(&user).await?;
    if count == 0 {
        console.info(format!("User {user} has no reports."));
        return Ok(0);
    }

    let reports = counted(count);
    if !force {
        let question = format!(
            "Remove user {user} from {reports} and delete the files they sent? This cannot be undone."
        );
        if !console.confirm(&question).default(false).await? {
            console.line("Nothing was changed.");
            return Ok(1);
        }
    }

    let count = forget_reporter(&user).await?;
    let reports = counted(count.try_into()?);
    console.info(format!("Removed user {user} from {reports}."));

    Ok(0)
}

fn counted(count: u64) -> String {
    format!("{count} report{}", if count == 1 { "" } else { "s" })
}

/// Send approved replies whose fix is live
#[command("feedback-board:release-replies")]
async fn release_replies(
    /// Report IDs to send without the live check
    ids: Vec<String>,
    /// The branch that is deployed. It has no effect yet: the commit in the deployed code counts
    #[arg(long)]
    branch: Option<String>,
    /// Show what would be sent
    #[arg(long)]
    dry_run: bool,
    console: &mut Console,
) -> laravel::Result<()> {
    let _ = branch;
    let config = laravel::config();
    let settings = config.section::<McpSettings>();
    if !settings.outcomes_on() {
        console.info("Agent outcomes are off, so nothing was sent.");
        return Ok(());
    }

    // An agent's own approval needs the highest level, also when it is sent later.
    let takes = |reply: &FeedbackPreparedReply| {
        settings.outcomes == McpOutcomes::Send || reply.approved_via == Some(Via::Board)
    };

    for id in &ids {
        let answer = match requested(id).await? {
            Err(answer) => answer.to_owned(),
            Ok(reply) if !takes(&reply) => {
                "waiting, a terminal approval is not sent at this ceiling.".to_owned()
            }
            Ok(reply) => {
                let reason = "sent on request without the live check";
                release(&reply, dry_run, reason).await
            }
        };
        console.line(format!("Report {id}: {answer}"));
    }
    if !ids.is_empty() {
        return Ok(());
    }

    let replies = FeedbackPreparedReply::query()
        .filter(FeedbackPreparedReply::state.eq(PreparedReplyState::Approved))
        .filter(FeedbackPreparedReply::outcome.eq(Status::Resolved))
        .order_by(FeedbackPreparedReply::id)
        .get()
        .await?;
    for reply in replies.iter().filter(|reply| takes(reply)) {
        let is_live = match &reply.commit_sha {
            None => Err("no pull request or commit to check"),
            Some(commit) => deployed::contains(commit)
                .await
                .ok_or("git cannot tell whether the commit is deployed"),
        };
        let answer = match is_live {
            Ok(true) => release(reply, dry_run, "the commit is in the deployed code").await,
            Ok(false) => "not live yet, the commit is not in the deployed code yet.".to_owned(),
            Err(reason) => format!("cannot tell, {reason}."),
        };
        console.line(format!("Report {}: {answer}", reply.feedback_item_id));
    }

    Ok(())
}

async fn requested(id: &str) -> laravel::Result<Result<FeedbackPreparedReply, &'static str>> {
    let Ok(report_id) = id.parse::<i64>() else {
        return Ok(Err("not found."));
    };
    if FeedbackItem::find(report_id).await?.is_none() {
        return Ok(Err("not found."));
    }

    let reply = FeedbackPreparedReply::query()
        .filter(FeedbackPreparedReply::feedback_item_id.eq(report_id))
        .filter(FeedbackPreparedReply::waiting())
        .latest(FeedbackPreparedReply::id)
        .first()
        .await?;

    Ok(match reply {
        None => Err("no prepared reply is waiting."),
        Some(reply) if reply.state == PreparedReplyState::Draft => Err(ONLY_DRAFT),
        Some(reply) => Ok(reply),
    })
}

const ONLY_DRAFT: &str = "the reply is a draft; a person has to approve it first.";

async fn release(reply: &FeedbackPreparedReply, dry_run: bool, reason: &str) -> String {
    if dry_run {
        return format!("live, would send ({reason}).");
    }
    let Err(error) = prepared_replies::release(reply, Via::Command).await else {
        return format!("sent ({reason}).");
    };

    let answer = match error.downcast_ref() {
        Some(Problem::NotWaiting) => "already sent or discarded.",
        Some(Problem::NotOpen) => "the report is closed, so the reply was discarded.",
        Some(Problem::ApproverGone) => {
            "the approver is no longer a developer, so the reply went back to draft."
        }
        Some(Problem::OnlyDraft(_)) => ONLY_DRAFT,
        _ => {
            laravel::report(error);
            "failed to send. The log says why."
        }
    };

    answer.to_owned()
}

#[cfg(test)]
mod tests {
    use laravel::db::{self, col, values};
    use laravel::model::{create, update};
    use laravel::process;
    use laravel::testing::prelude::*;

    use super::*;
    use crate::current_user::CurrentUser;
    use crate::factories::{developer, reporter};
    use crate::models::FeedbackComment;
    use crate::support::{User, create, with_agents};

    const COMMIT: &str = "0123456789abcdef0123456789abcdef01234567";

    fn with_drafts() -> Application {
        with_agents("drafts").create()
    }

    fn with_everything() -> Application {
        with_agents("send").create()
    }

    async fn approved(by: &CurrentUser, via: Via) -> laravel::Result<FeedbackPreparedReply> {
        let report = FeedbackItem::factory().create().await?;

        create!(FeedbackPreparedReply::factory().on(&report).approved_by(by, via) {
            commit_sha: Some(COMMIT),
        })
        .await
    }

    async fn state_of(reply: &FeedbackPreparedReply) -> laravel::Result<PreparedReplyState> {
        Ok(reply.fresh().await?.unwrap().state)
    }

    #[laravel::test(app = create)]
    async fn a_person_is_forgotten_after_a_question(app: Application) -> laravel::Result<()> {
        let lena = reporter().await?;
        let id = lena.id.clone();
        for _ in 0..2 {
            create!(FeedbackItem::factory() {
                reporter_type: Some(&lena.kind),
                reporter_id: Some(&lena.id),
            })
            .await?;
        }
        let command = format!("feedback-board:forget-reporter {id}");
        let question = format!(
            "Remove user {id} from 2 reports and delete the files they sent? This cannot be undone."
        );

        // Nobody answers a scheduled command.
        for asked in [
            app.command(&command),
            app.command(&command).expects_confirmation(&question, false),
        ] {
            asked
                .await
                .assert_exit_code(1)
                .assert_output_contains("Nothing was changed.");
            assert_eq!(count_reports_of(&id).await?, 2);
        }

        app.command(&command)
            .expects_confirmation(&question, true)
            .await
            .assert_successful()
            .assert_error_output_contains(&format!("Removed user {id} from 2 reports."));

        assert_eq!(count_reports_of(&id).await?, 0);
        app.command(&command)
            .await
            .assert_successful()
            .assert_error_output_contains(&format!("User {id} has no reports."));
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn a_deleted_user_is_forgotten_without_a_question(
        app: Application,
    ) -> laravel::Result<()> {
        let user = User::factory().create().await?;
        let id = user.id;
        create!(FeedbackItem::factory() {
            reporter_type: Some("user"),
            reporter_id: Some(id.to_string()),
        })
        .await?;
        user.delete().await?;

        app.command(&format!("feedback-board:forget-reporter {id} --force"))
            .await
            .assert_successful()
            .assert_error_output_contains(&format!("Removed user {id} from 1 report."));

        assert_eq!(count_reports_of(&id.to_string()).await?, 0);
        Ok(())
    }

    #[cfg_attr(not(feature = "mcp"), ignore = "only an agent prepares a reply")]
    #[laravel::test(app = with_drafts)]
    async fn a_reply_is_sent_once_its_fix_is_live(app: Application) -> laravel::Result<()> {
        let omar = developer().await?;
        let reply = approved(&omar, Via::Board).await?;
        let report = reply.feedback_item_id;
        let by_terminal = approved(&omar, Via::Terminal).await?;
        let mut declined = approved(&omar, Via::Board).await?;
        update!(declined {
            outcome: Status::Declined
        })
        .await?;
        let mut unknown = approved(&omar, Via::Board).await?;
        update!(unknown {
            commit_sha: None::<String>
        })
        .await?;
        let nothing_to_check = format!(
            "Report {}: cannot tell, no pull request or commit to check.",
            unknown.feedback_item_id
        );

        for (code, is_repository, arguments, answer, state) in [
            (
                1,
                "true",
                "",
                "not live yet, the commit is not in the deployed code yet.",
                PreparedReplyState::Approved,
            ),
            (
                128,
                "true",
                "",
                "not live yet, the commit is not in the deployed code yet.",
                PreparedReplyState::Approved,
            ),
            (
                128,
                "false",
                "",
                "cannot tell, git cannot tell whether the commit is deployed.",
                PreparedReplyState::Approved,
            ),
            (
                0,
                "true",
                " --dry-run --branch=main",
                "live, would send (the commit is in the deployed code).",
                PreparedReplyState::Approved,
            ),
            (
                0,
                "true",
                "",
                "sent (the commit is in the deployed code).",
                PreparedReplyState::Sent,
            ),
        ] {
            let _processes = process::fake()
                .with("git merge-base *", process::result().exit_code(code))
                .with("git rev-parse *", process::result().output(is_repository));

            app.command(&format!("feedback-board:release-replies{arguments}"))
                .await
                .assert_successful()
                .assert_output_contains(&format!("Report {report}: {answer}"))
                .assert_output_contains(&nothing_to_check)
                .assert_output_missing(&format!("Report {}:", by_terminal.feedback_item_id))
                .assert_output_missing(&format!("Report {}:", declined.feedback_item_id));

            assert_eq!(state_of(&reply).await?, state, "{answer}");
        }

        let sent = reply.fresh().await?.unwrap();
        assert_eq!(sent.sent_via, Some(Via::Command));
        let comment = FeedbackComment::query().first_or_fail().await?;
        assert_eq!(comment.author(), (Some("user"), Some(&*omar.id)));
        let report = FeedbackItem::find_or_fail(report).await?;
        assert_eq!(report.status, Status::Resolved);
        for reply in [&by_terminal, &declined, &unknown] {
            assert_eq!(state_of(reply).await?, PreparedReplyState::Approved);
        }
        Ok(())
    }

    #[cfg_attr(not(feature = "mcp"), ignore = "only an agent prepares a reply")]
    #[laravel::test(app = with_drafts)]
    async fn a_reply_that_fails_does_not_stop_the_next(app: Application) -> laravel::Result<()> {
        let omar = developer().await?;
        let broken = approved(&omar, Via::Board).await?;
        let next = approved(&omar, Via::Board).await?;
        db::table("feedback_items")
            .filter(col("id").eq(broken.feedback_item_id))
            .update(values! { status: "unknown" })
            .await?;
        let _processes = process::fake().with("git merge-base *", process::result());

        app.command("feedback-board:release-replies")
            .await
            .assert_successful()
            .assert_output_contains(&format!(
                "Report {}: failed to send. The log says why.",
                broken.feedback_item_id
            ))
            .assert_output_contains(&format!("Report {}: sent", next.feedback_item_id));

        assert_eq!(state_of(&broken).await?, PreparedReplyState::Approved);
        assert_eq!(state_of(&next).await?, PreparedReplyState::Sent);
        Ok(())
    }

    #[cfg_attr(not(feature = "mcp"), ignore = "only an agent prepares a reply")]
    #[laravel::test(app = with_drafts)]
    async fn replies_that_cannot_be_read_fail_the_command(app: Application) -> laravel::Result<()> {
        let reply = approved(&developer().await?, Via::Board).await?;
        db::table("feedback_prepared_replies")
            .update(values! { approved_via: "unknown" })
            .await?;
        let processes = process::fake();

        for arguments in [String::new(), format!(" {}", reply.feedback_item_id)] {
            app.command(&format!("feedback-board:release-replies{arguments}"))
                .await
                .assert_exit_code(1);
        }

        processes.assert_nothing_ran();
        app.assert_database_count("feedback_comments", 0).await;
        Ok(())
    }

    #[cfg_attr(not(feature = "mcp"), ignore = "only an agent prepares a reply")]
    #[laravel::test(app = with_everything)]
    async fn the_highest_level_also_sends_what_an_agent_approved(
        app: Application,
    ) -> laravel::Result<()> {
        let reply = approved(&developer().await?, Via::Terminal).await?;
        let _processes = process::fake().with("git merge-base *", process::result());

        app.command("feedback-board:release-replies")
            .await
            .assert_successful();

        assert_eq!(state_of(&reply).await?, PreparedReplyState::Sent);
        Ok(())
    }

    #[cfg_attr(not(feature = "mcp"), ignore = "only an agent prepares a reply")]
    #[laravel::test(app = with_drafts)]
    async fn named_reports_are_sent_without_a_check(app: Application) -> laravel::Result<()> {
        let omar = developer().await?;
        let processes = process::fake();
        let ready = approved(&omar, Via::Board).await?;
        let by_terminal = approved(&omar, Via::Terminal).await?;
        let gone = approved(&reporter().await?, Via::Board).await?;
        let closed = approved(&omar, Via::Board).await?;
        let mut report = FeedbackItem::find_or_fail(closed.feedback_item_id).await?;
        update!(report {
            status: Status::Closed
        })
        .await?;
        let on = FeedbackItem::factory().create().await?;
        let draft = FeedbackPreparedReply::factory().on(&on).create().await?;
        let without = FeedbackItem::factory().create().await?.id.to_string();
        let expected = [
            (
                ready.feedback_item_id.to_string(),
                "sent (sent on request without the live check).",
            ),
            (
                by_terminal.feedback_item_id.to_string(),
                "waiting, a terminal approval is not sent at this ceiling.",
            ),
            (
                gone.feedback_item_id.to_string(),
                "the approver is no longer a developer, so the reply went back to draft.",
            ),
            (
                closed.feedback_item_id.to_string(),
                "the report is closed, so the reply was discarded.",
            ),
            (draft.feedback_item_id.to_string(), ONLY_DRAFT),
            (without, "no prepared reply is waiting."),
            ("999999".to_owned(), "not found."),
            ("12x".to_owned(), "not found."),
        ];
        let ids: Vec<&str> = expected.iter().map(|(id, _)| &**id).collect();

        let done = app
            .command(&format!("feedback-board:release-replies {}", ids.join(" ")))
            .await;

        done.assert_successful();
        for (id, answer) in &expected {
            done.assert_output_contains(&format!("Report {id}: {answer}"));
        }
        for (reply, state) in [
            (&ready, PreparedReplyState::Sent),
            (&by_terminal, PreparedReplyState::Approved),
            (&gone, PreparedReplyState::Draft),
            (&closed, PreparedReplyState::Discarded),
            (&draft, PreparedReplyState::Draft),
        ] {
            assert_eq!(state_of(reply).await?, state);
        }
        processes.assert_nothing_ran();
        Ok(())
    }

    #[cfg_attr(not(feature = "mcp"), ignore = "only an agent prepares a reply")]
    #[laravel::test(app = with_drafts)]
    async fn git_never_sees_what_is_not_a_commit(app: Application) -> laravel::Result<()> {
        let mut reply = approved(&developer().await?, Via::Board).await?;
        let processes = process::fake();

        for commit in [
            "--output=/tmp/x",
            "HEAD",
            &COMMIT[1..],
            &COMMIT.to_uppercase(),
        ] {
            update!(reply {
                commit_sha: Some(commit)
            })
            .await?;

            app.command("feedback-board:release-replies")
                .await
                .assert_output_contains("cannot tell, git cannot tell whether");
        }

        processes.assert_nothing_ran();
        assert_eq!(state_of(&reply).await?, PreparedReplyState::Approved);
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn nothing_is_sent_while_agents_write_no_replies(
        app: Application,
    ) -> laravel::Result<()> {
        let reply = approved(&developer().await?, Via::Board).await?;

        app.command(&format!(
            "feedback-board:release-replies {}",
            reply.feedback_item_id
        ))
        .await
        .assert_successful()
        .assert_error_output_contains("Agent outcomes are off, so nothing was sent.");

        assert_eq!(state_of(&reply).await?, PreparedReplyState::Approved);
        Ok(())
    }
}
