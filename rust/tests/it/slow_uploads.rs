use std::io;
use std::time::Duration;

use laravel::axum::body::{self, Body};
use laravel::http::client::Attachment;
use laravel::http::middleware::Timeout;
use laravel::http::{Next, Request, Response, header, middleware};
use laravel::testing::prelude::*;
use laravel::{Application, storage, stream};
use tokio::time::sleep;

use crate::board::desk::Desk;
use crate::support::pictures::PNG;
use crate::support::{comment_by, configure};

#[middleware]
async fn slow_connection(request: Request, next: Next) -> laravel::Result<Response> {
    let request = request.into_http();
    let is_form = request
        .headers()
        .get(header::CONTENT_TYPE)
        .is_some_and(|kind| kind.as_bytes().starts_with(b"multipart/"));
    if !is_form {
        return Ok(next.run(Request::from_http(request)).await);
    }

    let (head, contents) = request.into_parts();
    let contents = body::to_bytes(contents, usize::MAX).await?;
    let slowly = Body::from_stream(stream::once(async move {
        sleep(Duration::from_millis(400)).await;
        Ok::<_, io::Error>(contents)
    }));
    let request = laravel::axum::extract::Request::from_parts(head, slowly);

    Ok(next.run(Request::from_http(request)).await)
}

fn on_a_slow_connection() -> Application {
    configure()
        .with_middleware(|middleware, _| {
            middleware.web(|web| {
                web.append((Timeout::after(300.milliseconds()), slow_connection));
            });
        })
        .create()
}

#[laravel::test(app = on_a_slow_connection)]
async fn only_a_file_gets_more_time_to_arrive(app: Application) -> laravel::Result<()> {
    storage::fake("local")?;
    let desk = Desk::new(&app).await?;
    let comment = comment_by(&desk.lena, "reporter", desk.report, false).await?;
    let report = format!("reports/{}", desk.report);

    for (path, user, status) in [
        (format!("{report}/attachments"), &desk.lena, 201),
        (format!("{report}/replies"), &desk.lena, 201),
        (format!("comments/{comment}/attachments"), &desk.lena, 201),
        (format!("board/{report}/comments"), &desk.omar, 201),
        (format!("{report}/answer"), &desk.lena, 503),
    ] {
        app.post(format!("/feedback-board/api/v1/{path}"))
            .acting_as(user)
            .form([("internal", "0")])
            .attach("file", Attachment::from_data(PNG, "after.png"))
            .await
            .assert_status(status);
    }
    Ok(())
}
