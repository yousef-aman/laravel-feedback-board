use laravel::axum::Extension;
use laravel::config::Section;
use laravel::http::{StatusCode, header};
use laravel::model::create;
use laravel::prelude::*;
use laravel::{crypt, db, lang};
use serde_json::{Value, json};

use super::attachments;
use super::once::{self, Once, Purpose};
use crate::context::{Context, PageRoute};
use crate::current_user::CurrentUser;
use crate::events::FeedbackCreated;
use crate::models::{
    ActivityAction, FeedbackActivity, FeedbackItem, ReportPolicy, ReportType, TextFormat,
};
use crate::pages;
use crate::settings::Settings;
use crate::signed_query::SignedQuery;
use crate::time::iso;

const MAX_ADDRESS: usize = 2048;
const MAX_REPORTER: usize = 255;
const MAX_BROWSER: usize = 2048;

#[laravel::input]
#[validate(anyone)]
pub struct NewReport {
    #[validate(required)]
    r#type: ReportType,
    // PostgreSQL refuses a text that has a NUL in it.
    #[validate(required, not_regex(r"\x00"), max_length(255))]
    title: String,
    #[validate(not_regex(r"\x00"), max_length(16_000))]
    description: Option<String>,
    format: Option<TextFormat>,
    // Nothing in here is checked, because it must never cost the report.
    page: Option<Value>,
}

#[laravel::query]
pub struct Address {
    route: Option<String>,
}

pub async fn store(
    Extension(user): Extension<CurrentUser>,
    settings: Section<Settings>,
    context: Inject<Context>,
    Query(address): Query<Address>,
    request: Request,
) -> laravel::Result<(StatusCode, Json<Value>)> {
    user.authorize(ReportPolicy::create, ()).await?;
    let input: NewReport = request.validate().await?;

    let route = address.route.and_then(|route| crypt::decrypt(&route).ok());
    let origin = origin(&request, input.page.as_ref(), route, &settings, &context).await;
    let project = settings.project.clone();
    let id = once::create(request.headers(), &user, Purpose::Report, {
        let user = user.clone();
        async move |once| save(&user, input, origin, &project, &once).await
    });
    let report = FeedbackItem::find_or_fail(id.await?).await?;

    let id = report.id.to_string();
    let keys = request.encrypter()?;
    // The files are answered in the language of the page too.
    let page = request
        .extension::<SignedQuery>()
        .map(|page| SignedQuery::new(keys, &page.locale, &user.id));
    let query = page.iter().flat_map(SignedQuery::pairs);
    let parameters: Vec<_> = [("feedback_item", &*id)].into_iter().chain(query).collect();

    Ok((
        StatusCode::CREATED,
        Json(json!({
            "data": {
                "id": report.id,
                "url": route!(pages::reports, [("report", report.id)])?,
                "attachments": {
                    "url": route!(attachments::store, parameters)?,
                    "max_files": settings.max_files,
                    "open_until": iso(attachments::open_until(report.created_at)),
                },
            },
        })),
    ))
}

async fn save(
    user: &CurrentUser,
    input: NewReport,
    origin: Value,
    project: &str,
    once: &Once,
) -> laravel::Result<i64> {
    let now = laravel::now().timestamp();
    let format = input
        .description
        .as_ref()
        .and_then(|_| input.format?.stored());

    db::transaction(async |_| {
        let report = create!(FeedbackItem {
            project,
            reporter_type: Some(&user.kind),
            reporter_id: Some(&user.id),
            reporter_name: Some(cut(&user.person.name, MAX_REPORTER)),
            reporter_email: user
                .person
                .email
                .as_deref()
                .map(|email| cut(email, MAX_REPORTER)),
            title: &input.title,
            description: input.description.as_ref(),
            description_format: format,
            r#type: input.r#type,
            meta: Some(origin),
            created_at: now,
            reporter_activity_at: Some(now),
        })
        .await?;
        create!(FeedbackActivity {
            feedback_item_id: report.id,
            actor_type: Some(&user.kind),
            actor_id: Some(&user.id),
            action: ActivityAction::Created,
            to_status: Some(report.status),
        })
        .await?;
        FeedbackCreated {
            report_id: report.id,
        }
        .dispatch()
        .await?;

        once.remember(report.id).await
    })
    .await
}

async fn origin(
    request: &Request,
    page: Option<&Value>,
    route: Option<PageRoute>,
    settings: &Settings,
    context: &Context,
) -> Value {
    let is_address =
        |address: &String| !address.is_empty() && address.chars().count() <= MAX_ADDRESS;
    let address = page
        .and_then(|page| page.get("url")?.as_str().map(str::to_owned))
        .filter(is_address)
        .or_else(|| header_text(request, header::REFERER).filter(is_address));
    let component = page.and_then(|page| page.get("inertia")?.get("component")?.as_str());

    let mut origin = json!({ "locale": lang::locale() });
    if settings.context {
        origin["context"] = context
            .of_page(address.as_deref(), component, route.as_ref())
            .await;
    }
    if let Some(address) = address {
        origin["url"] = address.into();
    }
    if let Some(browser) = header_text(request, header::USER_AGENT) {
        origin["user_agent"] = cut(&browser, MAX_BROWSER).into();
    }

    origin
}

fn cut(text: &str, length: usize) -> String {
    text.chars().take(length).collect()
}

// A header can be in any encoding, but the database and JSON only take UTF-8.
fn header_text(request: &Request, name: header::HeaderName) -> Option<String> {
    let value = request.headers().get(name)?;

    Some(String::from_utf8_lossy(value.as_bytes()).into_owned())
}

#[cfg(test)]
mod tests {
    use laravel::http::HeaderMap;

    use super::*;
    use crate::person::Person;
    use crate::support::create;

    #[laravel::test(app = create)]
    async fn a_long_name_and_address_are_cut() -> laravel::Result<()> {
        let lena = CurrentUser {
            kind: "user".to_owned(),
            id: "7".to_owned(),
            person: Person::new("ص".repeat(300)).email("e".repeat(300)),
        };
        let input = NewReport {
            r#type: ReportType::Bug,
            title: "The button is gone".to_owned(),
            description: None,
            format: None,
            page: None,
        };

        let headers = HeaderMap::new();
        let id = once::create(&headers, &lena, Purpose::Report, {
            let lena = lena.clone();
            async move |once| save(&lena, input, json!({}), "default", &once).await
        });

        let report = FeedbackItem::find_or_fail(id.await?).await?;
        assert_eq!(report.reporter_name, Some("ص".repeat(255)));
        assert_eq!(report.reporter_email, Some("e".repeat(255)));
        Ok(())
    }
}
