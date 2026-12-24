use laravel::model::{Faker, IntoCreate, create, factory};

use crate::FeedbackUser;
use crate::current_user::CurrentUser;
use crate::models::{FeedbackItem, ReportType};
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
