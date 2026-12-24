use laravel::model::{Faker, IntoCreate, create, factory};
use laravel::str;

use crate::FeedbackUser;
use crate::current_user::CurrentUser;
use crate::models::{
    FeedbackAgentKey, FeedbackItem, FeedbackPreparedReply, PreparedReplyState, ReplyImage,
    ReportType, Status, Via,
};
use crate::support::User;

impl From<&User> for CurrentUser {
    fn from(user: &User) -> Self {
        Self {
            kind: "user".to_owned(),
            id: user.id.to_string(),
            person: user.feedback_person(),
        }
    }
}

pub async fn developer() -> laravel::Result<CurrentUser> {
    Ok((&User::factory().developer().create().await?).into())
}

pub async fn reporter() -> laravel::Result<CurrentUser> {
    Ok((&User::factory().create().await?).into())
}

#[factory(FeedbackItem)]
pub struct FeedbackItemFactory;

impl FeedbackItemFactory {
    fn definition(fake: &mut Faker) -> impl IntoCreate<FeedbackItem> {
        create!(FeedbackItem {
            project: "default",
            title: fake.sentence(),
            r#type: ReportType::Bug,
        })
    }
}

#[factory(FeedbackAgentKey)]
pub struct FeedbackAgentKeyFactory;

impl FeedbackAgentKeyFactory {
    fn definition(_: &mut Faker) -> impl IntoCreate<FeedbackAgentKey> {
        create!(FeedbackAgentKey {
            owner_type: "user",
            owner_id: "7",
            name: "laptop",
            key_hash: str::random(64),
        })
    }
}

#[factory(FeedbackPreparedReply)]
pub struct FeedbackPreparedReplyFactory;

impl FeedbackPreparedReplyFactory {
    fn definition(_: &mut Faker) -> impl IntoCreate<FeedbackPreparedReply> {
        create!(FeedbackPreparedReply {
            outcome: Status::Resolved,
            body: "Fixed.",
            state: PreparedReplyState::Draft,
            agent_key_name: "laptop",
            prepared_by_type: "user",
            prepared_by_id: "7",
            image: ReplyImage::default(),
            ..
        })
    }

    pub fn on(self, report: &FeedbackItem) -> Self {
        let report_id = report.id;
        self.state(move |reply, _| reply.feedback_item_id(report_id))
    }

    pub fn approved_by(self, approver: &CurrentUser, via: Via) -> Self {
        let approver = approver.clone();
        self.state(move |reply, _| {
            reply
                .state(PreparedReplyState::Approved)
                .approved_by_type(Some(&approver.kind))
                .approved_by_id(Some(&approver.id))
                .approved_via(Some(via))
                .approved_at(Some(laravel::now()))
        })
    }

    pub fn with_image(self, path: &str) -> Self {
        let path = path.to_owned();
        self.state(move |reply, _| {
            reply.image(ReplyImage {
                disk: Some("local".to_owned()),
                path: Some(path.clone()),
                name: Some("after.png".to_owned()),
                mime: Some("image/png".to_owned()),
                size: Some(68),
            })
        })
    }
}
