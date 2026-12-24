use laravel::crypt::Encrypter;
use laravel::http::{Next, middleware};
use laravel::lang;
use laravel::prelude::*;
use laravel::view::minijinja::{Error, ErrorKind, State, Value, context};

use crate::context::PageRoute;
use crate::current_user::{Access, CurrentUser};
use crate::directory::Directory;
use crate::documents::Documents;
use crate::http::config;
use crate::texts::Texts;

tokio::task_local! {
    // A template function can't ask the database, so it finds the reader of its page here.
    static READER: Option<Reader>;
}

#[derive(Clone)]
struct Reader {
    user: CurrentUser,
    access: Access,
    texts: Inject<Texts>,
    keys: Encrypter,
    page: Option<PageRoute>,
}

#[middleware]
pub async fn meet_reader(
    directory: Inject<dyn Directory>,
    texts: Inject<Texts>,
    request: Request,
    next: Next,
) -> Response {
    let is_page = !request.expects_json() && request.header("x-inertia").is_none();
    let reader = if is_page {
        // The page itself works without the button.
        reader(&directory, &texts, &request)
            .await
            .unwrap_or_else(|error| {
                laravel::report(error);
                None
            })
    } else {
        None
    };

    READER.scope(reader, next.run(request)).await
}

async fn reader(
    directory: &Inject<dyn Directory>,
    texts: &Inject<Texts>,
    request: &Request,
) -> laravel::Result<Option<Reader>> {
    let Some(user) = directory.current(request).await? else {
        return Ok(None);
    };
    let Some(access) = user.access().await? else {
        return Ok(None);
    };

    Ok(Some(Reader {
        user,
        access,
        texts: texts.clone(),
        keys: request.encrypter()?.clone(),
        page: PageRoute::of(request),
    }))
}

pub fn feedback_board(state: &State<'_, '_>) -> Result<Value, Error> {
    let reader = READER.try_with(Clone::clone).unwrap_or_default();
    // An Inertia layout is rendered once, so its button is there before anyone signs in.
    if reader.is_none() && state.lookup("inertia_head").is_none() {
        return Ok(Value::from(""));
    }

    let failed =
        |error: laravel::Error| Error::new(ErrorKind::InvalidOperation, format!("{error:#}"));
    let document = reader
        .map(|reader| {
            Documents::new(&reader.user, &reader.texts, &reader.keys)
                .button(reader.access, reader.page.as_ref())
        })
        .transpose()
        .map_err(failed)?;
    let config_url = route!(config::show, [("lang", lang::locale())]).map_err(failed)?;

    state
        .env()
        .get_template("feedback-board::launcher")?
        .render(context! { document, config_url })
        .map(Value::from_safe_string)
}
