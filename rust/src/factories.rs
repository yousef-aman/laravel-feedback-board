use laravel::model::{Faker, IntoCreate, create, factory};
use laravel::str;

use crate::FeedbackUser;
use crate::current_user::CurrentUser;
use crate::models::{
    ActivityAction, FeedbackActivity, FeedbackAgentKey, FeedbackAttachment, FeedbackChecklist,
    FeedbackComment, FeedbackItem, FeedbackLabel, FeedbackMember, FeedbackPreparedReply,
    FeedbackTask, LabelColor, PreparedReplyState, ReplyImage, ReportType, Status, Via,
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

// Another label, another member, and a checklist with one task of two done.
pub async fn add_plan(report: &FeedbackItem) -> laravel::Result<()> {
    let label = create!(FeedbackLabel {
        name: "Phones",
        color: LabelColor::Red
    })
    .await?;
    report.labels().attach([label.id]).await?;
    let member = developer().await?;
    create!(FeedbackMember {
        feedback_item_id: report.id,
        member_type: &member.kind,
        member_id: &member.id,
    })
    .await?;
    let checklist = create!(FeedbackChecklist {
        feedback_item_id: report.id,
        title: "Now"
    })
    .await?;
    for (position, text) in [(1, "Ask"), (2, "Fix")] {
        create!(FeedbackTask {
            feedback_checklist_id: checklist.id,
            text,
            done: position == 1,
            position,
        })
        .await?;
    }

    Ok(())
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

#[factory(FeedbackComment)]
pub struct FeedbackCommentFactory;

impl FeedbackCommentFactory {
    fn definition(fake: &mut Faker) -> impl IntoCreate<FeedbackComment> {
        create!(FeedbackComment {
            body: fake.sentence(),
            ..
        })
    }

    pub fn on(self, report: &FeedbackItem) -> Self {
        let report_id = report.id;
        self.state(move |comment, _| comment.feedback_item_id(report_id))
    }

    pub fn by(self, author: &CurrentUser) -> Self {
        let author = author.clone();
        self.state(move |comment, _| {
            comment
                .author_type(Some(&author.kind))
                .author_id(Some(&author.id))
        })
    }

    pub fn internal(self) -> Self {
        self.state(|comment, _| comment.is_internal(true))
    }
}

#[factory(FeedbackAttachment)]
pub struct FeedbackAttachmentFactory;

impl FeedbackAttachmentFactory {
    fn definition(_: &mut Faker) -> impl IntoCreate<FeedbackAttachment> {
        create!(FeedbackAttachment {
            disk: "local",
            path: str::random(40),
            original_name: "screen.png",
            mime: Some("image/png"),
            ..
        })
    }

    pub fn on(self, report: &FeedbackItem) -> Self {
        let report_id = report.id;
        self.state(move |file, _| file.feedback_item_id(report_id))
    }
}

#[factory(FeedbackActivity)]
pub struct FeedbackActivityFactory;

impl FeedbackActivityFactory {
    fn definition(_: &mut Faker) -> impl IntoCreate<FeedbackActivity> {
        create!(FeedbackActivity {
            action: ActivityAction::Created,
            ..
        })
    }

    pub fn on(self, report: &FeedbackItem) -> Self {
        let report_id = report.id;
        self.state(move |change, _| change.feedback_item_id(report_id))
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
