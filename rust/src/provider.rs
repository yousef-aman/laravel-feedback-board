use std::sync::Arc;

use laravel::config::{Config, Env};
use laravel::container::{Container, Registrar};
use laravel::embed::Embedded;
use laravel::foundation::ServiceProvider;

use crate::context::Context;
use crate::directory::{Directory, Users};
use crate::http::Refusal;
#[cfg(feature = "mcp")]
use crate::mcp;
use crate::person::FeedbackUser;
#[cfg(feature = "mcp")]
use crate::settings::McpSettings;
use crate::settings::Settings;
use crate::texts::Texts;
use crate::{NAMESPACE, checks, http, launcher, migrations};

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
    texts: Option<Embedded>,
}

impl<U> FeedbackBoard<U> {
    /// The package as it comes. [`Settings`] change how it behaves, and [`texts`](Self::texts) what
    /// it says.
    #[must_use]
    pub const fn new() -> Self {
        Self {
            users: Users::new(),
            texts: None,
        }
    }

    /// Replaces texts of the screens, and adds languages.
    ///
    /// The files are named after their locale, such as `ar.json`. They have the shape of the
    /// package's own files, and only need the texts that differ:
    ///
    /// ```json
    /// { "launcher": "Tell us", "form": { "submit": "Send" } }
    /// ```
    ///
    /// Embed the directory: `.texts(laravel::embed!("lang/feedback-board"))`.
    #[must_use]
    pub fn texts(mut self, files: Embedded) -> Self {
        self.texts = Some(files);
        self
    }

    /// Chooses the developers who hear by mail about a new report and what its reporter writes, in
    /// place of the addresses in `FEEDBACK_BOARD_DEVELOPER_EMAIL`.
    ///
    /// ```no_run
    /// # use feedback_board::{FeedbackBoard, FeedbackUser, Person};
    /// # use laravel::prelude::*;
    /// # #[laravel::model::model]
    /// # #[derive(laravel::auth::Authenticatable)]
    /// # pub struct User {
    /// #     id: i64,
    /// #     name: String,
    /// #     is_admin: bool,
    /// #     #[serde(skip)]
    /// #     password: laravel::hash::PasswordHash,
    /// #     #[serde(skip)]
    /// #     remember_token: Option<laravel::auth::RememberToken>,
    /// # }
    /// # impl FeedbackUser for User {
    /// #     fn feedback_person(&self) -> Person { Person::new(&self.name) }
    /// # }
    /// # let _ =
    /// FeedbackBoard::<User>::new()
    ///     .notify_developers(|| User::query().filter(User::is_admin.eq(true)).get())
    /// # ;
    /// ```
    ///
    /// Each mail goes to the address, and in the language, of the user's [`Person`](crate::Person).
    #[must_use]
    pub fn notify_developers<F, Fut>(mut self, find: F) -> Self
    where
        F: Fn() -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Vec<U>>> + Send + 'static,
    {
        self.users.find_developers(find);
        self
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

    async fn boot(&self, app: &Container) -> laravel::Result<()> {
        checks::check(app.config())
    }

    fn register(&self, app: &mut Registrar) {
        let settings = app.config().section::<Settings>().clone();
        let context = Context::new(&app.config().app, settings.app_version.as_deref());
        let fallback = app.config().app.fallback_locale.clone();

        app.instance_as(Arc::new(self.users.clone()) as Arc<dyn Directory>);
        app.instance(context);
        app.instance(Texts::new(self.texts, fallback));
        app.migrations().add(migrations());
        app.discover(env!("CARGO_CRATE_NAME"));
        app.routing().assets(NAMESPACE, laravel::embed!("dist"));
        // With other settings, a route itself can fail before `boot` names the problems.
        if checks::check(app.config()).is_ok() {
            #[cfg(feature = "mcp")]
            if app.config().section::<McpSettings>().enabled {
                let settings = settings.clone();
                app.routing()
                    .routes(move |route| mcp::routes(route, &settings));
            }
            app.routing()
                .web(move |route| http::routes(route, &settings));
        }
        app.middleware().web(|web| {
            web.prepend(http::answer_as_api);
            web.append(launcher::meet_reader);
        });
        app.errors()
            .render(|refusal: &Refusal, _, status| Some(refusal.to_response(status)));
        app.views()
            .namespace(NAMESPACE, laravel::embed!("resources/views"))
            .minijinja(|environment| {
                environment.add_function("feedback_board", launcher::feedback_board);
            });
    }
}
