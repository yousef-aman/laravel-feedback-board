use laravel::auth::Authorizable;

use crate::models::FeedbackItem;
use crate::person::Person;

/// The signed-in user. The columns that name a user hold both their kind and their ID.
#[derive(Clone, Debug)]
pub struct CurrentUser {
    pub kind: String,
    pub id: String,
    pub person: Person,
}

impl Authorizable for CurrentUser {}

/// What a user can do as a reporter.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Access {
    /// Send reports, and follow them.
    Form,
    /// Follow the reports that they sent before they lost the permission to send more.
    Reports,
}

impl CurrentUser {
    pub async fn access(&self) -> laravel::Result<Option<Access>> {
        if self.person.can_report {
            return Ok(Some(Access::Form));
        }

        let has_reports = FeedbackItem::query()
            .filter(FeedbackItem::sent_by(self))
            .exists()
            .await?;

        Ok(has_reports.then_some(Access::Reports))
    }
}
