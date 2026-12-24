use feedback_board::{FeedbackUser, Person};
use laravel::auth::{Authenticatable, RememberToken};
use laravel::hash::PasswordHash;
use laravel::model::{Faker, IntoCreate, create, factory, model};
use laravel::str::Uuid;

#[model]
#[derive(Authenticatable)]
pub struct User {
    pub id: i64,
    pub name: String,
    pub email: String,
    #[default]
    pub is_developer: bool,
    #[default]
    pub can_report: bool,
    #[serde(skip)]
    pub password: PasswordHash,
    #[serde(skip)]
    pub remember_token: Option<RememberToken>,
}

impl FeedbackUser for User {
    fn feedback_person(&self) -> Person {
        Person::new(&self.name)
            .email(&self.email)
            .developer(self.is_developer)
            .can_report(self.can_report)
    }
}

#[factory(User)]
pub struct UserFactory;

impl UserFactory {
    fn definition(fake: &mut Faker) -> impl IntoCreate<User> {
        create!(User {
            name: fake.name(),
            email: fake.unique().email(),
            password: "password",
        })
    }

    pub fn developer(self) -> Self {
        self.state(|user, _| user.is_developer(true))
    }

    pub fn follower(self) -> Self {
        self.state(|user, _| user.can_report(false))
    }
}

/// A user with a UUID.
#[model]
#[derive(Authenticatable)]
pub struct Member {
    pub id: Uuid,
    pub email: String,
    #[serde(skip)]
    pub password: PasswordHash,
    #[serde(skip)]
    pub remember_token: Option<RememberToken>,
}

impl FeedbackUser for Member {
    fn feedback_person(&self) -> Person {
        Person::new(&self.email)
    }
}

/// A user whose key is a text in a column of another name.
#[model]
#[derive(Authenticatable)]
pub struct Account {
    #[key]
    #[auth(id)]
    pub code: String,
    pub email: String,
    #[serde(skip)]
    pub password: PasswordHash,
    #[serde(skip)]
    pub remember_token: Option<RememberToken>,
}

impl FeedbackUser for Account {
    fn feedback_person(&self) -> Person {
        Person::new(&self.email)
    }
}
