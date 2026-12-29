use laravel::model::model;

use crate::names::Someone;
use crate::team;

// A developer who works on a report besides its assignee.
#[model(table = "feedback_item_members")]
pub struct FeedbackMember {
    pub id: i64,
    pub feedback_item_id: i64,
    pub member_type: String,
    pub member_id: String,
}

impl FeedbackMember {
    pub fn key(&self) -> String {
        team::key(&self.member_type, &self.member_id)
    }

    pub fn as_someone(&self) -> Someone<'_> {
        (Some(&self.member_type), Some(&self.member_id))
    }
}
