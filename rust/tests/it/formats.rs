use laravel::Application;
use laravel::db;
use laravel::http::client::Attachment;
use laravel::storage;
use laravel::testing::TestRequest;
use laravel::testing::prelude::*;
use serde_json::Value;

use crate::board::desk::Desk;
use crate::support::pictures::PNG;
use crate::support::{REPORTS, comment_by, create};

const TEXT: &str = "1. Open **Orders**\n2. Press Save:\n\n   ![save.png](image:save12345)";

// Whoever writes a report, a reply, an answer or a note says how it is written.
fn every_text(desk: &Desk<'_>) -> [(TestRequest, Value); 4] {
    let app = desk.app;
    let to_the_reporter = app.post(desk.address("/comments"));
    let to_the_team = app.post(desk.address("/comments"));

    [
        (
            app.post(REPORTS).acting_as(&desk.lena),
            json!({ "type": "bug", "title": "Save fails", "description": TEXT }),
        ),
        (
            app.post(format!("{REPORTS}/{}/replies", desk.report))
                .acting_as(&desk.lena),
            json!({ "body": TEXT }),
        ),
        (
            to_the_reporter.acting_as(&desk.omar),
            json!({ "body": TEXT, "internal": false }),
        ),
        (
            to_the_team.acting_as(&desk.omar),
            json!({ "body": TEXT, "internal": true }),
        ),
    ]
}

#[laravel::test(app = create)]
async fn a_new_text_is_kept_as_it_was_written(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;

    for (format, stored) in [
        (Some("markdown"), Some("markdown")),
        (Some("plain"), None),
        (None, None),
    ] {
        for (request, mut body) in every_text(&desk) {
            let (table, column) = match body.get("description") {
                Some(_) => ("feedback_items", "description"),
                None => ("feedback_comments", "body"),
            };
            if let Some(format) = format {
                body["format"] = json!(format);
            }

            request.json(body).await.assert_status(201);

            let format = format!("{column}_format");
            let last: Vec<(String, Option<String>)> = db::table(table)
                .select([column, &format])
                .latest("id")
                .limit(1)
                .get()
                .await?;
            assert_eq!(last, [(TEXT.to_owned(), stored.map(str::to_owned))]);
        }
    }
    for (request, mut body) in every_text(&desk) {
        body["format"] = json!("html");
        request.json(body).await.assert_invalid(&["format"]);
    }
    Ok(())
}

#[laravel::test(app = create)]
async fn a_report_without_a_text_has_no_format(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;

    let report = json!({ "type": "bug", "title": "Save fails", "format": "markdown" });
    app.post(REPORTS)
        .acting_as(&desk.lena)
        .json(report)
        .await
        .assert_status(201);

    app.assert_database_missing(
        "feedback_items",
        json!({ "description_format": "markdown" }),
    )
    .await;
    Ok(())
}

#[laravel::test(app = create)]
async fn an_image_between_the_lines_has_a_key_and_no_other_file(
    app: Application,
) -> laravel::Result<()> {
    let _disk = storage::fake("local")?;
    let desk = Desk::new(&app).await?;
    let hers = comment_by(&desk.lena, "reporter", desk.report, false).await?;
    let his = comment_by(&desk.omar, "developer", desk.report, true).await?;
    let report = format!("{REPORTS}/{}", desk.report);
    let comments = "/feedback-board/api/v1/comments";
    let add = async |user, address: &str, name: &str, contents: &[u8], key: &str| {
        app.post(address)
            .acting_as(user)
            .form([("key", key), ("body", TEXT), ("internal", "0")])
            .attach("file", Attachment::from_data(contents.to_vec(), name))
            .await
    };
    let addresses = [
        (&desk.lena, format!("{report}/attachments")),
        (&desk.lena, format!("{report}/replies")),
        (&desk.lena, format!("{comments}/{hers}/attachments")),
        (&desk.omar, desk.address("/comments")),
        (&desk.omar, format!("{comments}/{his}/attachments")),
    ];

    for (index, (user, address)) in addresses.iter().enumerate() {
        let key = format!("save1234{index}");
        add(*user, address, "save.png", PNG, &key)
            .await
            .assert_status(201);
        app.assert_database_has("feedback_attachments", json!({ "inline_key": key }))
            .await;

        for key in ["short", "SAVE12345", "../../etc/passwd", &"a".repeat(33)] {
            add(*user, address, "save.png", PNG, key)
                .await
                .assert_invalid(&["key"]);
        }
    }

    let (user, address) = &addresses[0];
    add(*user, address, "app.log", b"GPS module failed", "file12345")
        .await
        .assert_status(201)
        .assert_json_path("data.key", json!(null));
    Ok(())
}
