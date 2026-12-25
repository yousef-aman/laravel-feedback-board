use laravel::db::{self, col, values};
use laravel::storage;
use laravel::testing::prelude::*;

use super::desk::Desk;
use crate::support::pictures::PNG;
use crate::support::{create, with_agents};

fn create_with_agents() -> Application {
    with_agents("drafts").create()
}

const PATH: &str = "feedback-board/after.png";

async fn reply_with_image(desk: &Desk<'_>, name: &str, mime: &str) -> laravel::Result<i64> {
    let id = desk.prepare("Fixed.").await?;
    storage::disk("local")?.put(PATH, PNG).await?;
    db::table("feedback_prepared_replies")
        .filter(col("id").eq(id))
        .update(values! {
            image_disk: "local",
            image_path: PATH,
            image_name: name,
            image_mime: mime,
            image_size: i64::try_from(PNG.len())?,
        })
        .await?;

    Ok(id)
}

#[cfg_attr(not(feature = "mcp"), ignore = "only an agent prepares a reply")]
#[laravel::test(app = create_with_agents)]
async fn the_image_of_a_reply_is_for_developers(app: Application) -> laravel::Result<()> {
    storage::fake("local")?;
    let desk = Desk::new(&app).await?;
    reply_with_image(&desk, "after.png", "IMAGE/PNG").await?;
    let address = desk.open().await["prepared"]["image_url"].clone();
    let address = address.as_str().unwrap();

    let answer = app.get(address).acting_as(&desk.omar).await;

    answer
        .assert_ok()
        .assert_header("content-type", "image/png")
        .assert_header("content-disposition", "inline; filename=\"after.png\"")
        .assert_header("x-content-type-options", "nosniff")
        .assert_header("cache-control", "no-store, private")
        .assert_header(
            "content-security-policy",
            "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox",
        );
    assert_eq!(answer.bytes(), PNG);
    app.get(address)
        .acting_as(&desk.lena)
        .await
        .assert_forbidden();
    app.get(address).await.assert_redirect_to("/login");
    Ok(())
}

#[laravel::test(app = create_with_agents)]
async fn there_is_no_image_where_there_is_none_to_show(app: Application) -> laravel::Result<()> {
    let disk = storage::fake("local")?;
    let desk = Desk::new(&app).await?;
    let without = desk.prepare("Fixed.").await?;
    let page = reply_with_image(&desk, "page.html", "text/html").await?;
    let named_as_page = reply_with_image(&desk, "page.html", "image/png").await?;
    let lost = reply_with_image(&desk, "after.png", "image/png").await?;
    let on_an_old_disk = reply_with_image(&desk, "after.png", "image/png").await?;
    disk.delete(PATH).await?;
    db::table("feedback_prepared_replies")
        .filter(col("id").eq(on_an_old_disk))
        .update(values! { image_disk: "old" })
        .await?;

    for id in [without, page, named_as_page, lost, on_an_old_disk, 999_999] {
        app.get(format!("/feedback-board/prepared-replies/{id}/image"))
            .acting_as(&desk.omar)
            .await
            .assert_not_found();
    }
    app.get("/feedback-board/prepared-replies/latest/image")
        .acting_as(&desk.omar)
        .await
        .assert_not_found();
    Ok(())
}

#[laravel::test(app = create)]
async fn no_image_is_shown_while_agents_prepare_no_replies(
    app: Application,
) -> laravel::Result<()> {
    storage::fake("local")?;
    let desk = Desk::new(&app).await?;
    let id = reply_with_image(&desk, "after.png", "image/png").await?;

    app.get(format!("/feedback-board/prepared-replies/{id}/image"))
        .acting_as(&desk.omar)
        .await
        .assert_not_found();
    Ok(())
}
