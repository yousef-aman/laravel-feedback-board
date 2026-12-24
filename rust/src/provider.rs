use std::sync::Arc;

use laravel::config::{Config, Env};
use laravel::container::Registrar;
use laravel::foundation::ServiceProvider;

use crate::directory::{Directory, Users};
use crate::migrations;
use crate::person::FeedbackUser;

/// Adds the feedback board to an application whose users are `U`.
///
/// ```no_run
/// # use feedback_board::{FeedbackBoard, FeedbackUser, Person};
/// # #[laravel::model::model]
/// # #[derive(laravel::auth::Authenticatable)]
/// # pub struct User {
/// #     id: i64,
/// #     name: String,
/// #     #[serde(skip)]
/// #     password: laravel::hash::PasswordHash,
/// #     #[serde(skip)]
/// #     remember_token: Option<laravel::auth::RememberToken>,
/// # }
/// # impl FeedbackUser for User {
/// #     fn feedback_person(&self) -> Person { Person::new(&self.name) }
/// # }
/// laravel::Application::configure().with_providers(|providers| {
///     providers.add(FeedbackBoard::<User>::new());
/// });
/// ```
pub struct FeedbackBoard<U> {
    users: Users<U>,
}

impl<U> FeedbackBoard<U> {
    #[must_use]
    pub const fn new() -> Self {
        Self {
            users: Users::new(),
        }
    }
}

impl<U> Default for FeedbackBoard<U> {
    fn default() -> Self {
        Self::new()
    }
}

impl<U: FeedbackUser> ServiceProvider for FeedbackBoard<U> {
    fn config(&self, config: &mut Config, env: &Env) {
        config.discover(env!("CARGO_CRATE_NAME"), env);
    }

    fn register(&self, app: &mut Registrar) {
        app.instance_as(Arc::new(self.users) as Arc<dyn Directory>);
        app.migrations().add(migrations());
    }
}
