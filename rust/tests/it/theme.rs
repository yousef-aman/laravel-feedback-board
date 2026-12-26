use feedback_board::{Theme, set_theme};
use laravel::Application;
use laravel::http::{Next, Request, Response, middleware};
use laravel::testing::prelude::*;

use crate::support::{User, configure, document};

#[middleware]
async fn choose_theme(request: Request, next: Next) -> Response {
    if request.cookie("theme").as_deref() == Some("dark") {
        set_theme(Theme::Dark);
    }

    next.run(request).await
}

fn with_a_choice() -> Application {
    configure()
        .with_middleware(|middleware, _| {
            middleware.web(|web| {
                web.append(choose_theme);
            });
        })
        .create()
}

#[laravel::test(app = with_a_choice)]
async fn a_reader_chooses_the_theme(app: Application) -> laravel::Result<()> {
    let user = User::factory().developer().create().await?;
    let get = |path: &str, theme: &str| app.get(path).acting_as(&user).cookie("theme", theme);

    for (theme, scheme) in [("dark", "dark"), ("class", "light")] {
        for path in ["/feedback-board/feedback", "/feedback-board/feedback/board"] {
            let page = get(path, theme).await;
            page.assert_see_html(&format!(
                "<meta name=\"color-scheme\" content=\"{scheme}\">"
            ))
            .assert_see_html(&format!("data-fb-theme=\"{theme}\""));
            assert_eq!(document(&page.text()).unwrap()["theme"], theme);
        }
        let page = document(&get("/page", theme).await.text()).unwrap();
        assert_eq!(page["theme"], theme);
        let button = get("/feedback-board/api/v1/config", theme).await.json();
        assert_eq!(button["data"]["theme"], theme);
    }
    Ok(())
}
