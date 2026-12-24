use laravel::axum::Extension;
use laravel::lang;
use laravel::prelude::*;
use serde_json::{Value, json};

use crate::current_user::CurrentUser;
use crate::documents::Documents;
use crate::locale;
use crate::texts::Texts;

#[laravel::query]
pub struct Page {
    lang: Option<String>,
}

/// The document of the button, for a page that was loaded before its reader signed in.
pub async fn show(
    Extension(user): Extension<CurrentUser>,
    texts: Inject<Texts>,
    Query(page): Query<Page>,
    request: Request,
) -> laravel::Result<Json<Value>> {
    if let Some(locale) = page.lang.filter(|name| locale::is_locale(name)) {
        lang::set_locale(&locale);
    }

    let document = match user.access().await? {
        Some(access) => Documents::new(&user, &texts, request.encrypter()?).button(access)?,
        None => Value::Null,
    };

    Ok(Json(json!({ "data": document })))
}
