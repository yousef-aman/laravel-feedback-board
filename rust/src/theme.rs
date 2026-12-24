use laravel::context;

use crate::settings::{Settings, Theme};

const KEY: &str = "feedback-board.theme";

/// Sets the theme for the rest of the request, instead of the one in the
/// [`Settings`](crate::Settings).
///
/// ```no_run
/// # use laravel::http::{Next, Request, Response, middleware};
/// use feedback_board::{Theme, set_theme};
///
/// #[middleware]
/// async fn choose_theme(request: Request, next: Next) -> Response {
///     if request.cookie("theme").as_deref() == Some("dark") {
///         set_theme(Theme::Dark);
///     }
///
///     next.run(request).await
/// }
/// ```
pub fn set_theme(theme: Theme) {
    context::add_hidden(KEY, theme);
}

pub fn theme() -> Theme {
    context::get_hidden(KEY).unwrap_or_else(|| laravel::config().section::<Settings>().theme)
}
