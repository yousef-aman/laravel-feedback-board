mod activity;
mod agent_key;
mod attachment;
mod comment;
mod item;
mod prepared_reply;
mod read;

pub use activity::{ActivityAction, FeedbackActivity};
pub use agent_key::AgentLevel;
pub use attachment::FeedbackAttachment;
pub use comment::{AuthorRole, FeedbackComment};
pub use item::{FeedbackItem, Priority, ReportPolicy, ReportType, ReporterAnswer, Status};

#[cfg_attr(
    not(test),
    expect(unused_imports, reason = "the board and the agents use these tables")
)]
pub use {agent_key::FeedbackAgentKey, prepared_reply::FeedbackPreparedReply, read::FeedbackRead};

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
        assert_eq!(FeedbackActivity::all().await?.len(), 55);
        assert_eq!(FeedbackAgentKey::all().await?.len(), 3);
        assert_eq!(FeedbackPreparedReply::all().await?.len(), 3);
        assert_eq!(FeedbackRead::all().await?.len(), 5);

        Ok(())
    }
}
