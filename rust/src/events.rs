use laravel::event::Event;
use laravel::queue::Queueable;

use crate::models::Status;

/// A report got another status.
#[derive(Clone, Debug, Event, Queueable)]
pub struct FeedbackStatusChanged {
    pub report_id: i64,
    pub from: Status,
    pub to: Status,
    /// The ID of the user who changed it, a developer or the reporter.
    pub actor_id: String,
    /// The ID of the comment that explains the change, if there is one.
    pub reply_id: Option<i64>,
}
