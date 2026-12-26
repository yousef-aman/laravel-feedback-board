use laravel::event::Event;
use laravel::queue::Queueable;

use crate::models::Status;

/// A user sent a report.
#[derive(Clone, Debug, Event, Queueable)]
pub struct FeedbackCreated {
    pub report_id: i64,
}

/// A report got a comment: a reply, or a note between developers.
#[derive(Clone, Debug, Event, Queueable)]
pub struct FeedbackReplied {
    pub report_id: i64,
    pub comment_id: i64,
    /// Whether only developers may read it.
    pub is_internal: bool,
    /// Whether another event of the same change already tells about it, such as
    /// [`FeedbackStatusChanged`].
    pub is_quiet: bool,
}

/// A report got another status.
#[derive(Clone, Debug, Event, Queueable)]
pub struct FeedbackStatusChanged {
    pub report_id: i64,
    pub from: Status,
    pub to: Status,
    /// The ID of the user who changed it, a developer or the reporter.
    pub actor_id: String,
    /// The ID of the comment that explains the change, if there is one.
    pub comment_id: Option<i64>,
}

/// The reporter of a resolved report said that the problem is still there.
#[derive(Clone, Debug, Event, Queueable)]
pub struct FeedbackReopened {
    pub report_id: i64,
    /// The ID of the comment that says what is still wrong, if the reporter wrote one.
    pub comment_id: Option<i64>,
}
