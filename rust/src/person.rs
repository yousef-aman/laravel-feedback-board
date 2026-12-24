use laravel::auth::Authenticatable;
use laravel::model::Model;

/// A user of the application, as the feedback board sees them.
#[derive(Clone, Debug)]
pub struct Person {
    pub(crate) name: String,
    pub(crate) email: Option<String>,
    pub(crate) is_developer: bool,
    pub(crate) can_report: bool,
}

impl Person {
    /// Someone who may send reports, and who isn't a developer.
    pub fn new(name: impl Into<String>) -> Self {
        Self {
            name: name.into(),
            email: None,
            is_developer: false,
            can_report: true,
        }
    }

    /// The address that developers see next to the person's reports.
    #[must_use]
    pub fn email(mut self, email: impl Into<String>) -> Self {
        self.email = Some(email.into()).filter(|email| !email.is_empty());
        self
    }

    /// Whether the person reads and answers every report on the board.
    #[must_use]
    pub const fn developer(mut self, is_developer: bool) -> Self {
        self.is_developer = is_developer;
        self
    }

    /// Whether the person may send reports. Someone who may not still reads the answers to the
    /// reports they already sent.
    #[must_use]
    pub const fn can_report(mut self, can_report: bool) -> Self {
        self.can_report = can_report;
        self
    }

    pub(crate) fn label(&self) -> Option<&str> {
        label(Some(&self.name), self.email.as_deref())
    }
}

// How the developers see someone. A name can be missing, or only spaces.
pub(crate) fn label<'a>(name: Option<&'a str>, email: Option<&'a str>) -> Option<&'a str> {
    [name, email]
        .into_iter()
        .flatten()
        .find(|text| !text.trim().is_empty())
}

/// Tells the feedback board who a user of the application is.
///
/// ```no_run
/// # use feedback_board::{FeedbackUser, Person};
/// # use laravel::prelude::*;
/// # #[laravel::model::model]
/// # #[derive(laravel::auth::Authenticatable)]
/// # pub struct User {
/// #     id: i64,
/// #     name: String,
/// #     email: String,
/// #     is_admin: bool,
/// #     #[serde(skip)]
/// #     password: laravel::hash::PasswordHash,
/// #     #[serde(skip)]
/// #     remember_token: Option<laravel::auth::RememberToken>,
/// # }
/// impl FeedbackUser for User {
///     fn feedback_person(&self) -> Person {
///         Person::new(&self.name).email(&self.email).developer(self.is_admin)
///     }
/// }
/// ```
pub trait FeedbackUser: Model + Authenticatable<Id = <Self as Model>::Key> {
    fn feedback_person(&self) -> Person;
}
