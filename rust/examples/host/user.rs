use feedback_board::{FeedbackUser, Person};
use laravel::auth::{Authenticatable, RememberToken};
use laravel::hash::PasswordHash;
use laravel::model::{create, model};

pub const DEVELOPER: &str = "omar@example.com";

#[model]
#[derive(Authenticatable)]
pub struct User {
    pub id: i64,
    pub name: String,
    pub email: String,
    #[default]
    pub is_admin: bool,
    #[serde(skip)]
    pub password: PasswordHash,
    #[serde(skip)]
    pub remember_token: Option<RememberToken>,
}

impl FeedbackUser for User {
    fn feedback_person(&self) -> Person {
        Person::new(&self.name)
            .email(&self.email)
            .developer(self.is_admin)
    }
}

// Someone who sends reports, and a developer who answers them.
pub async fn create_accounts() -> laravel::Result<()> {
    if User::query().exists().await? {
        return Ok(());
    }

    for (name, email, is_admin) in [
        ("Lena Hart", "lena@example.com", false),
        ("Omar Haddad", DEVELOPER, true),
    ] {
        create!(User {
            name,
            email,
            is_admin,
            password: "password"
        })
        .await?;
    }

    Ok(())
}
