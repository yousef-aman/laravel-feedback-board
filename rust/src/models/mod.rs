mod activity;
mod agent_key;
mod attachment;
mod checklist;
mod comment;
mod item;
mod label;
mod member;
mod prepared_reply;
mod read;
mod text_format;

pub use activity::{ActivityAction, Assignee, FeedbackActivity};
pub use agent_key::{AgentLevel, FeedbackAgentKey};
pub use attachment::FeedbackAttachment;
pub use checklist::{FeedbackChecklist, FeedbackTask};
pub use comment::{AuthorRole, FeedbackComment};
pub use item::{FeedbackItem, Priority, ReportPolicy, ReportType, ReporterAnswer, Status};
pub use label::{FeedbackLabel, LabelColor};
pub use member::FeedbackMember;
pub use prepared_reply::{FeedbackPreparedReply, PreparedReplyState, ReplyImage, Via};
pub use read::FeedbackRead;
pub use text_format::TextFormat;

#[cfg(test)]
mod tests {
    use laravel::Application;

    use super::*;
    use crate::support::{Scenario, create_recorded};

    #[laravel::test(app = create_recorded)]
    async fn every_model_reads_its_table(app: Application) -> laravel::Result<()> {
        let _scenario = Scenario::insert(&app).await?;

        assert_eq!(FeedbackItem::all().await?.len(), 10);
        assert_eq!(FeedbackComment::all().await?.len(), 15);
        assert_eq!(FeedbackAttachment::all().await?.len(), 8);
        assert_eq!(FeedbackActivity::all().await?.len(), 59);
        assert_eq!(FeedbackAgentKey::all().await?.len(), 3);
        assert_eq!(FeedbackPreparedReply::all().await?.len(), 3);
        assert_eq!(FeedbackRead::all().await?.len(), 6);
        assert_eq!(FeedbackLabel::all().await?.len(), 3);
        assert_eq!(FeedbackMember::all().await?.len(), 3);
        assert_eq!(FeedbackChecklist::all().await?.len(), 3);
        assert_eq!(FeedbackTask::all().await?.len(), 4);

        Ok(())
    }
}
