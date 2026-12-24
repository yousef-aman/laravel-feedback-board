use laravel::auth::Authorizable;

use crate::models::FeedbackItem;
use crate::person::Person;

#[derive(Clone, Debug)]
pub struct CurrentUser {
    pub kind: String,
    pub id: String,
    pub person: Person,
}

impl Authorizable for CurrentUser {}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Access {
    Form,
    // Someone who may not send any more still follows their earlier reports.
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
