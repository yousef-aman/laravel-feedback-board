use laravel::config::Section;
use laravel::container::Inject;
use laravel::http::{HeaderValue, Next, Request, Response, header, middleware};
use laravel::{lang, task};

use crate::directory::Directory;
use crate::settings::Settings;
use crate::signed_query::SignedQuery;

const NEVER_STORED: &str = "no-store, private";

// It runs before the framework can refuse a request, so that those answers are JSON too.
#[middleware]
pub async fn answer_as_api(
    settings: Section<Settings>,
    mut request: Request,
    next: Next,
) -> Response {
    let api = format!("/{}/api/", settings.route_prefix.trim_matches('/'));
    if !request.path().starts_with(&api) {
        return next.run(request).await;
    }

    request
        .headers_mut()
        .insert(header::ACCEPT, HeaderValue::from_static("application/json"));

    never_stored(next.run(request).await)
}

#[middleware]
pub async fn read_signed_query(mut request: Request, next: Next) -> laravel::Result<Response> {
    if let Some(query) = SignedQuery::of(request.uri(), request.encrypter()?)? {
        lang::set_locale(&query.locale);
        request.extensions_mut().insert(query);
    }

    Ok(next.run(request).await)
}

#[middleware]
pub async fn identify(
    directory: Inject<dyn Directory>,
    mut request: Request,
    next: Next,
) -> laravel::Result<Response> {
    let Some(user) = directory.current(&request).await? else {
        laravel::abort!(401, "Unauthenticated.");
    };
    // A page that was made for someone else gets the same answer as a guest.
    if let Some(query) = request.extension::<SignedQuery>()
        && !query.is_for(request.encrypter()?, &user.id)
    {
        laravel::abort!(401, "Unauthenticated.");
    }
    request.extensions_mut().insert(user);

    Ok(next.run(request).await)
}

// A browser that goes away stops its request, but a change that has begun ends with everything that
// the application does about it.
#[middleware]
pub async fn to_the_end(request: Request, next: Next) -> laravel::Result<Response> {
    Ok(task::spawn(async move { next.run(request).await }).await?)
}

pub fn never_stored(response: Response) -> Response {
    response.with_header(header::CACHE_CONTROL, NEVER_STORED)
}
