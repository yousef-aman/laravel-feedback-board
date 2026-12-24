//! The two pages of the package, for links to them.
//!
//! In code, `route!(feedback_board::pages::reports)?`, and in a template,
//! `{{ route("feedback_board::pages::reports") }}`. The parameter `report` opens one report:
//! `route!(feedback_board::pages::board, [("report", 15)])?`.

use laravel::axum::Extension;
use laravel::lang;
use laravel::prelude::*;
use serde_json::Value;

use crate::current_user::CurrentUser;
use crate::documents::Documents;
use crate::http::never_stored;
use crate::models::ReportPolicy;
use crate::settings::{Settings, Theme};
use crate::texts::Texts;

/// "My reports": what someone sent, and the answers to it.
pub async fn reports(
    Extension(user): Extension<CurrentUser>,
    texts: Inject<Texts>,
    request: Request,
) -> laravel::Result<Response> {
    let Some(access) = user.access().await? else {
        laravel::abort!(403);
    };
    let document = Documents::new(&user, &texts, request.encrypter()?).reports_screen(access)?;

    Ok(page(
        "feedback-board-reports",
        "board.my_reports",
        &document,
        &texts,
    ))
}

/// The board, for developers.
pub async fn board(
    Extension(user): Extension<CurrentUser>,
    texts: Inject<Texts>,
    request: Request,
) -> laravel::Result<Response> {
    user.authorize(ReportPolicy::manage, ()).await?;
    let document = Documents::new(&user, &texts, request.encrypter()?).board_screen()?;

    Ok(page(
        "feedback-board-kanban",
        "board.title",
        &document,
        &texts,
    ))
}

fn page(screen: &str, title: &str, document: &Value, texts: &Texts) -> Response {
    let words = texts.current();
    let theme = laravel::config().section::<Settings>().theme;
    let color_scheme = match theme {
        // Nothing on this page has the class `dark`.
        Theme::Class | Theme::Light => "light",
        Theme::Dark => "dark",
        Theme::System => "light dark",
    };
    let page = view(
        "feedback-board::page",
        data! {
            "screen" => screen,
            "title" => words.get(title),
            "locale" => crate::locale::tag(&lang::locale()),
            "dir" => words.get("dir"),
            "theme" => theme,
            "color_scheme" => color_scheme,
            "document" => document,
        },
    );

    never_stored(page.into_response())
}
