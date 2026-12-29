use std::io;

use laravel::axum::body::{self, Body};
use laravel::db::{self, col, values};
use laravel::http::client::Attachment;
use laravel::http::{Next, Request, Response, middleware};
use laravel::stream::TryStreamExt;
use laravel::testing::prelude::*;
use laravel::{Application, storage, stream};

use crate::support::pictures::PNG;
use crate::support::{REPORTS, User, comment_by, configure, send_report};

const FORGET: &str = "x-forget";

// The user is allowed to send, and is forgotten before the last byte is there.
#[middleware]
async fn forget_while_sending(request: Request, next: Next) -> laravel::Result<Response> {
    let (head, contents) = request.into_http().into_parts();
    let id = head.headers.get(FORGET).cloned();
    let contents = body::to_bytes(contents, usize::MAX).await?;
    let contents = Body::from_stream(stream::once(async move {
        if let Some(id) = id {
            let id = id.to_str().map_err(io::Error::other)?;
            feedback_board::forget_reporter(id)
                .await
                .map_err(io::Error::other)?;
        }
        Ok::<_, io::Error>(contents)
    }));
    let request = laravel::axum::extract::Request::from_parts(head, contents);

    Ok(next.run(Request::from_http(request)).await)
}

fn on_a_slow_connection() -> Application {
    configure()
        .with_middleware(|middleware, _| {
            middleware.web(|web| {
                web.append(forget_while_sending);
            });
        })
        .create()
}

#[laravel::test(app = on_a_slow_connection)]
async fn nothing_is_saved_of_a_reporter_who_is_forgotten_while_they_send(
    app: Application,
) -> laravel::Result<()> {
    app.freeze_second();
    let disk = storage::fake("local")?;
    let lena = User::factory().create().await?;

    for path in [
        "attachments",
        "replies",
        "comment",
        "answer",
        "answer with a note",
        "edit",
        "comment edit",
    ] {
        let report = send_report(&app, &lena).await["id"].as_i64().unwrap();
        let comment = comment_by(&lena, "reporter", report, false).await?;
        db::table("feedback_items")
            .filter(col("id").eq(report))
            .update(values! { status: "resolved", resolved_at: laravel::now() })
            .await?;
        let address = match path {
            "comment" => format!("/feedback-board/api/v1/comments/{comment}/attachments"),
            "comment edit" => format!("/feedback-board/api/v1/comments/{comment}/edit"),
            "answer" | "answer with a note" => format!("{REPORTS}/{report}/answer"),
            _ => format!("{REPORTS}/{report}/{path}"),
        };
        let request = app
            .post(address)
            .acting_as(&lena)
            .header(FORGET, lena.id.to_string());

        let refused = match path {
            "answer" | "answer with a note" => {
                let note = (path != "answer").then_some("It is me, Lena.");
                request
                    .json(json!({
                        "fixed": note.is_none(),
                        "asked_at": laravel::now().timestamp(),
                        "note": note,
                    }))
                    .await
            }
            "edit" | "comment edit" => {
                request
                    .json(json!({
                        "title": "It is me, Lena.",
                        "description": null,
                        "body": "It is me, Lena.",
                        "format": "plain",
                        "edited_at": null,
                    }))
                    .await
            }
            _ => {
                request
                    .form([("body", "It is me, Lena.")])
                    .attach("file", Attachment::from_data(PNG, "lena.png"))
                    .await
            }
        };

        refused.assert_status(403);
        let not_theirs = app
            .post(format!("{REPORTS}/{report}/replies"))
            .acting_as(&lena)
            .json(json!({ "body": "Again." }))
            .await;
        assert_eq!(refused.json(), not_theirs.json(), "{path}");
        for (table, who) in [
            ("feedback_comments", "author_id"),
            ("feedback_activities", "actor_id"),
        ] {
            let theirs = db::table(table).filter(col(who).is_not_null());
            assert_eq!(theirs.count().await?, 0, "{path}: {table}");
        }
        assert_eq!(
            db::table("feedback_attachments").count().await?,
            0,
            "{path}"
        );
        let files: Vec<String> = disk.all_files("").try_collect().await?;
        assert!(files.is_empty(), "{path}: {files:?}");
        app.assert_database_has(
            "feedback_items",
            json!({
                "id": report,
                "status": "resolved",
                "reporter_answer": null,
                "edited_at": null,
            }),
        )
        .await;
        app.assert_database_has(
            "feedback_comments",
            json!({ "id": comment, "edited_at": null }),
        )
        .await;
    }
    Ok(())
}
