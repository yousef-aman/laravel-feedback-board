use laravel::auth::Authorizable;
use laravel::http::Request;
use laravel::resolve;
use laravel::url::vendor_asset;
use serde::Serialize;
use serde_json::Value;

use crate::NAMESPACE;
use crate::context::PageRoute;
use crate::current_user::{Access, CurrentUser};
use crate::directory::Directory;
use crate::documents::Documents;
use crate::models::ReportPolicy;
use crate::texts::Texts;

/// What a page of the application needs to show a screen of the feedback board.
///
/// ```html
/// {% if reports.config %}
/// <feedback-board-reports class="fb-scope">
///     <script type="application/json">{{ reports.config|tojson }}</script>
/// </feedback-board-reports>
/// <script type="module" src="{{ reports.script }}"></script>
/// {% endif %}
/// ```
///
/// The element of the board is `<feedback-board-kanban>`.
#[derive(Clone, Debug, Serialize)]
pub struct Screen {
    /// The address of the script that draws the screen.
    pub script: String,
    /// What the screen starts from. `None` for someone who may not open it, and for a guest.
    pub config: Option<Value>,
}

impl Screen {
    fn new(config: Option<Value>) -> Self {
        Self {
            script: vendor_asset(NAMESPACE, "screens.js"),
            config,
        }
    }
}

/// "My reports", for a page of the application.
///
/// ```no_run
/// # use laravel::inertia::{self, props};
/// # use laravel::prelude::*;
/// async fn support(request: Request) -> laravel::Result<impl IntoResponse> {
///     Ok(inertia::render("Support", props! {
///         reports => feedback_board::reports_screen(&request).await?,
///     }))
/// }
/// ```
pub async fn reports_screen(request: &Request) -> laravel::Result<Screen> {
    let config = for_reporter(request, |documents, access| {
        documents.reports_screen(access)
    });

    Ok(Screen::new(config.await?))
}

/// The board, for a page of the application. Only developers may open it.
pub async fn board_screen(request: &Request) -> laravel::Result<Screen> {
    let Some(user) = current_user(request).await? else {
        return Ok(Screen::new(None));
    };
    if !user.can(ReportPolicy::manage, ()).await? {
        return Ok(Screen::new(None));
    }
    let texts = resolve::<Texts>().await?;
    let config = Documents::new(&user, &texts, request.encrypter()?).board_screen()?;

    Ok(Screen::new(Some(config)))
}

/// The document of the button, which an Inertia application shares as the prop `feedbackBoard`.
///
/// ```no_run
/// # use laravel::inertia::{self, Props, props};
/// # use laravel::prelude::*;
/// # struct HandleInertiaRequests;
/// impl inertia::Middleware for HandleInertiaRequests {
///     async fn share(&self, request: &Request) -> laravel::Result<Props> {
///         Ok(props! {
///             feedbackBoard => feedback_board::button(request).await?,
///         })
///     }
/// }
/// ```
pub async fn button(request: &Request) -> laravel::Result<Option<Value>> {
    for_reporter(request, |documents, access| {
        documents.button(access, PageRoute::of(request).as_ref())
    })
    .await
}

async fn for_reporter(
    request: &Request,
    document: impl FnOnce(&Documents, Access) -> laravel::Result<Value>,
) -> laravel::Result<Option<Value>> {
    let Some(user) = current_user(request).await? else {
        return Ok(None);
    };
    let Some(access) = user.access().await? else {
        return Ok(None);
    };
    let texts = resolve::<Texts>().await?;

    document(&Documents::new(&user, &texts, request.encrypter()?), access).map(Some)
}

async fn current_user(request: &Request) -> laravel::Result<Option<CurrentUser>> {
    resolve::<dyn Directory>().await?.current(request).await
}
