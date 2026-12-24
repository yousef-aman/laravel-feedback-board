use laravel::auth::Authenticatable;
use laravel::model::Model;

use crate::locale::is_locale;

/// A user of the application, as the feedback board sees them.
#[derive(Clone, Debug)]
pub struct Person {
    pub(crate) name: String,
    pub(crate) email: Option<String>,
    pub(crate) is_developer: bool,
    pub(crate) can_report: bool,
    pub(crate) locale: Option<String>,
}

impl Person {
    /// Someone who may send reports, and who isn't a developer.
    pub fn new(name: impl Into<String>) -> Self {
        Self {
            name: name.into(),
            email: None,
            is_developer: false,
            can_report: true,
            locale: None,
        }
    }

    /// The address that developers see next to the person's reports, and in place of an empty name.
    /// The person's mail goes to it.
    #[must_use]
    pub fn email(mut self, email: impl IntoText) -> Self {
        self.email = email.into_text().filter(|email| !email.is_empty());
        self
    }

    /// The language of the person's mail, such as `ar`. Without one, a mail is in the language of
    /// whoever caused it.
    #[must_use]
    pub fn locale(mut self, locale: impl IntoText) -> Self {
        self.locale = locale.into_text().filter(|locale| is_locale(locale));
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
    ///
    /// ```
    /// # use feedback_board::Person;
    /// # struct User { name: String, is_customer: bool }
    /// # impl User { fn feedback_person(&self) -> Person {
    /// Person::new(&self.name).can_report(self.is_customer)
    /// # } }
    /// ```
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

/// What [`Person::email`] and [`Person::locale`] take: a text, or an `Option` of one.
pub trait IntoText {
    /// The text, if there is one.
    fn into_text(self) -> Option<String>;
}

impl IntoText for String {
    fn into_text(self) -> Option<String> {
        Some(self)
    }
}

impl IntoText for &String {
    fn into_text(self) -> Option<String> {
        Some(self.clone())
    }
}

impl IntoText for &str {
    fn into_text(self) -> Option<String> {
        Some(self.to_owned())
    }
}

impl<T: IntoText> IntoText for Option<T> {
    fn into_text(self) -> Option<String> {
        self?.into_text()
    }
}

impl IntoText for &Option<String> {
    fn into_text(self) -> Option<String> {
        self.clone()
    }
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
    /// The user's name, address, and rights on the board. They count from the next request on.
    fn feedback_person(&self) -> Person;
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn an_address_may_be_missing() {
        let text = "lena@app.test".to_owned();
        let column = Some(text.clone());
        let person = || Person::new("Lena");

        for person in [
            person().email(&text),
            person().email(text.as_str()),
            person().email(&column),
            person().email(column.as_deref()),
            person().email(column.clone()),
            person().email(text.clone()),
        ] {
            assert_eq!(person.email.as_ref(), Some(&text));
        }
        for person in [person(), person().email(""), person().email(&None)] {
            assert_eq!(person.email, None);
        }
    }
}
