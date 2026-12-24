# Feedback Board for Laravel for Rust

[![Latest version on crates.io](https://img.shields.io/crates/v/laravel-feedback-board)](https://crates.io/crates/laravel-feedback-board)
[![Documentation](https://img.shields.io/docsrs/laravel-feedback-board)](https://docs.rs/laravel-feedback-board)
[![Tests](https://img.shields.io/github/actions/workflow/status/yousef-aman/laravel-feedback-board/rust.yml?branch=main&label=tests)](https://github.com/yousef-aman/laravel-feedback-board/actions/workflows/rust.yml)
[![License](https://img.shields.io/crates/l/laravel-feedback-board)](https://github.com/yousef-aman/laravel-feedback-board/blob/main/rust/LICENSE)

A feedback board inside your app. Your users send reports with screenshots, and your developers answer them. Everything stays in your own database and on your own disk.

- **A report button** for every page of your app, with a form that takes files: picked, dropped or pasted.
- **"My reports"**, a page where people read the answers, reply with images, and say whether the problem is fixed.
- **A board** for developers, with six statuses, priorities, assignees, replies, internal notes and the history of each report.

There is nothing to build and no npm package to install. The screens speak 65 languages, right-to-left ones too, and have a dark mode.

The same package exists for [Laravel in PHP](https://github.com/yousef-aman/laravel-feedback-board#readme) and for [Laravel for Go](https://github.com/yousef-aman/laravel-feedback-board/blob/main/go/README.md).

## Requirements

- Rust 1.99 or newer.
- `laravel-rust` 0.5 with a database driver: `database-sqlite`, `database-mysql` or `database-postgres`. An app that has a database has one already. The package chooses none for you, and the framework does not compile without one.
- Users who sign in with Laravel's session guard. The package knows one user model and one guard.

## Installation

**1. Add the crate.** In your code its name is `feedback_board`.

```bash
cargo add laravel-feedback-board
```

**2. Say who your users are.** Implement `FeedbackUser` for your user model:

```rust
// src/models/user.rs
use feedback_board::{FeedbackUser, Person};

impl FeedbackUser for User {
    fn feedback_person(&self) -> Person {
        Person::new(&self.name)
            .email(&self.email)
            .developer(self.is_admin)
    }
}
```

`developer` decides who sees the board, with the reports of everyone. `is_admin` stands for whatever your app has for that. Without this line nobody is a developer.

**3. Add the package to your providers:**

```rust
// src/app.rs
use feedback_board::FeedbackBoard;

.with_providers(|providers| {
    providers.add(FeedbackBoard::<User>::new());
})
```

**4. Print the button in your layout**, before `</body>`:

```html
{{ feedback_board() }}
```

A guest gets no button, so a layout that also serves your sign-in page needs no check.

**5. Create the tables:**

```bash
laravel migrate
```

Sign in, and the button is in the corner of the page: at the right in a left-to-right language, at the left in a right-to-left one.

**Your sign-in page.** A guest who opens a page of the package is sent to the login page of your app. Laravel finds it by the attribute `#[laravel::auth::page(login)]` on its handler. Without one, a guest gets a plain `401`.

## The pages

| Page | Address | Handler | Who may open it |
|---|---|---|---|
| My reports | `/feedback-board/feedback` | `feedback_board::pages::reports` | Everyone who may report, or has reports |
| Feedback board | `/feedback-board/feedback/board` | `feedback_board::pages::board` | Developers. Others get `403` |

The form links to "My reports". Nothing links to the board, so add both to your navigation:

```html
<a href="{{ route("feedback_board::pages::reports") }}">My reports</a>
{% if user.is_admin %}<a href="{{ route("feedback_board::pages::board") }}">Feedback board</a>{% endif %}
```

Both take the parameter `report` to open one report. In code, that is `route!(feedback_board::pages::board, [("report", 15)])?`.

These are ordinary pages, not Inertia pages. In an Inertia app, link to them with `<a>`, not with `<Link>`.

## Who may report

Every signed-in user, until you say otherwise with `can_report`:

```rust
Person::new(&self.name).can_report(self.is_customer)
```

| | May report | May not, has reports | May not, has none |
|---|---|---|---|
| Button | Opens the form | Leads to "My reports" | None |
| "My reports" | Yes, with "New report" | Yes, without "New report" | `403` |
| Sending a report | Yes | `403` | `403` |
| Replying to their own reports | Yes | Yes | |

## Inertia

Print the button in the root view, after the page:

```html
<!-- resources/views/app.html -->
{{ inertia }}
{{ feedback_board() }}
```

Inertia renders this view only once, so share what the button needs as the prop `feedbackBoard`. Every visit then tells it who is signed in and in which language:

```rust
// src/http/middleware/handle_inertia_requests.rs
impl inertia::Middleware for HandleInertiaRequests {
    async fn share(&self, request: &Request) -> laravel::Result<Props> {
        Ok(props! {
            feedbackBoard => feedback_board::button(request).await?,
        })
    }
}
```

The button works with React, Vue and Svelte. A report names the component of the page it was sent from.

## A screen in a page of your own

"My reports" and the board can be a part of one of your pages. `reports_screen` and `board_screen` return what the page needs:

```rust
use laravel::prelude::*;

async fn support(request: Request) -> laravel::Result<impl IntoResponse> {
    Ok(view(
        "support",
        data! { "reports" => feedback_board::reports_screen(&request).await? },
    ))
}
```

```html
<!-- resources/views/support.html -->
{% if reports.config %}
<feedback-board-reports class="fb-scope">
    <script type="application/json">{{ reports.config|tojson }}</script>
</feedback-board-reports>
<script type="module" src="{{ reports.script }}"></script>
{% endif %}
```

`config` is `None` for a guest, and for someone who may not open the screen. The element of the board is `<feedback-board-kanban>`. Put only one screen on a page: both open the report that the address names, such as `/support?report=15`.

The attribute `standalone` adds the bar of the package's own pages, and `no-heading` leaves out the title of "My reports". [`docs/screens.md`](https://github.com/yousef-aman/laravel-feedback-board/blob/main/docs/screens.md) shows the same elements in Vue and Svelte, and both screens in [a React panel of Filament](https://github.com/yousef-aman/laravel-feedback-board/blob/main/docs/screens.md#filaments-react-panels).

## Settings

| Setting | Variable | Default | |
|---|---|---|---|
| `project` | `FEEDBACK_BOARD_PROJECT` | `default` | The project that new reports are filed under, for apps that share a database. |
| `theme` | `FEEDBACK_BOARD_THEME` | `class` | When the screens are dark. See [Dark mode and colours](#dark-mode-and-colours). |
| `disk` | `FEEDBACK_BOARD_DISK` | `local` | The disk for the files. Use a private one: the package checks who may open a file. |
| `context` | `FEEDBACK_BOARD_CONTEXT` | `true` | Whether a report keeps [the code of its page and your app's version](#what-a-report-keeps). |
| `app_version` | `FEEDBACK_BOARD_APP_VERSION` | the commit | The version to keep with a report. |
| `route_prefix` | | `feedback-board` | The first part of every address. |
| `directory` | | `feedback-board` | The folder of the files on the disk. |
| `max_kb` | | `10240` | The most kilobytes in one file. |
| `max_files` | | `10` | The most files in the form, and in one reply. |
| `extensions` | | `jpg` `jpeg` `png` `gif` `webp` `pdf` `txt` `log` | The files that a report takes. The content of a file has to match. A reply takes only the images among them. |
| `strip_metadata` | | `true` | Whether to remove the place and the camera from images. |
| `reports_per_minute` | | `10` | The reports that one user may send a minute. |
| `user_type` | | `user` | The name for your users in the `*_type` columns. |

The first five come from the environment. Change any of them in code:

```rust
// src/app.rs
use feedback_board::Settings;

.with_config(|config, _| {
    let settings = config.section_mut::<Settings>();
    settings.max_files = 5;
    settings.extensions.push("csv".to_owned());
})
```

An app does not start with a value that a variable cannot have, and the message names it:

```text
the environment is invalid:
  - `FEEDBACK_BOARD_THEME` is set to `blue`, which is invalid: it isn't `class`, `system`, `light`, or `dark`
```

## Limits

Each user has these limits. Above them the answer is `429`.

| | A minute |
|---|---|
| Reports | 10, or `reports_per_minute` |
| Replies, and answers to "Did this fix the problem?", together | 20 |
| Files added to reports and comments, together | 60 |

They are Laravel's token buckets, not windows. After 10 reports in a row, one more is possible every 6 seconds.

A file above `max_kb` is refused with a message that names it. A request above 16 MB is stopped earlier, by the framework's own limit, with `413`. With a `max_kb` above that, the package raises the limit on its own routes.

## Several servers

- **The cache.** The package keeps its limits and locks in your default cache store. The locks make sure that a repeated request creates nothing twice. With more than one server or process, that store has to be `database` or `redis`. A new app has `CACHE_STORE=database`; without the variable, it is `memory`, which each process has for itself. The `discard` store limits and locks nothing. A cache store of your own has to support locks and rate limits: without them, sending a report fails with `500`.
- **The files.** `disk` has to be one that all servers share, such as `s3`.

## Languages and texts

The screens follow the language of the request, the one that `lang::set_locale` chose. A language without its own file is looked for without its region, then in `APP_FALLBACK_LOCALE`, then in English.

The form, "My reports" and the board keep the language of the page they were opened on. Their requests carry it in a signed address, and it wins over a middleware of your app that sets another one.

To change texts, or to add a language, put files such as `en.json` in a folder of your app. They have the shape of [the package's own](https://github.com/yousef-aman/laravel-feedback-board/tree/main/rust/lang), and need only the texts that differ:

```json
{ "launcher": "Tell us", "form": { "submit": "Send" } }
```

Then embed the folder where you add the provider: `FeedbackBoard::<User>::new().texts(laravel::embed!("lang/feedback-board"))`.

The messages of failed validation, such as "The title field is required.", are Laravel's. They come from your app's language files: `laravel lang:publish ar` writes them to `lang/ar.json`, ready to translate.

## Dark mode and colours

| `theme` | Dark when |
|---|---|
| `class` | An element around the screen has the class `dark`. The package's own pages have no such element, and stay light. |
| `system` | The reader's operating system is. |
| `light` | Never. |
| `dark` | Always. |

When people choose a theme in your app, set it for each request, in a middleware of the `web` group:

```rust
use laravel::http::{Next, Request, Response, middleware};
use feedback_board::{Theme, set_theme};

#[middleware]
async fn choose_theme(request: Request, next: Next) -> Response {
    if request.cookie("theme").as_deref() == Some("dark") {
        set_theme(Theme::Dark);
    }

    next.run(request).await
}
```

Colours, corners and the font are CSS properties, such as `--fb-accent`. The [list](https://github.com/yousef-aman/laravel-feedback-board#styling--theming) is the same for all three packages, and so is [how to move the button](https://github.com/yousef-aman/laravel-feedback-board/blob/main/docs/screens.md#colours-dark-mode-and-position):

```css
:root {
    --fb-accent: #0d9488;
    --fb-accent-hover: #0f766e;
}
```

The scripts and the stylesheet come from your app's own address, under `/vendor/feedback-board/`. With a nonce from `view::use_csp_nonce`, the button and the package's pages carry it.

## What a report keeps

A report keeps the address of the page it was sent from, and the browser. So that a developer finds the code without asking, it also keeps the route and its handler, the Inertia component, your app's version and environment, and the version of the framework. Only developers see any of it. `FEEDBACK_BOARD_CONTEXT=false` turns the second part off.

The version is the short hash of the commit when the app runs from a Git checkout. A deployed app usually does not, so set `FEEDBACK_BOARD_APP_VERSION` in your deployment.

## Events

| Event | When |
|---|---|
| `FeedbackCreated` | Someone sent a report. |
| `FeedbackReplied` | A report got a reply, or a note between developers (`is_internal`). |
| `FeedbackStatusChanged` | A report got another status. |
| `FeedbackReopened` | A reporter answered that the problem is still there. |

They carry the ids of what changed, and are heard once the change is saved:

```rust
// src/listeners/count_fixed_reports.rs
use feedback_board::{FeedbackStatusChanged, Status};
use laravel::cache;
use laravel::event::{Event, listener};
use laravel::prelude::*;

#[listener]
pub async fn count_fixed_reports(event: Event<FeedbackStatusChanged>) -> laravel::Result<()> {
    if event.to == Status::Resolved {
        cache::increment_or_add("fixed-reports", 1, 30.days()).await?;
    }

    Ok(())
}
```

## Personal data

A photo from a phone can carry the place it was taken and the device. The package removes that from JPEG, PNG and WebP files before it stores them. The picture itself is not compressed again. Other files are stored as they were sent. `strip_metadata = false` turns this off.

A report keeps the name and the e-mail address that its reporter had when they sent it. Developers see them, and other reporters never do.

## The JSON API

The screens use a JSON API that your own code can use too. It is the same in all three packages: [`docs/report-api.md`](https://github.com/yousef-aman/laravel-feedback-board/blob/main/docs/report-api.md).

## What it does not have

These are only in the package for PHP: sending reports to GitHub, Slack or a webhook, AI triage, the AI runner, captured server errors, reporters on a second guard, and the plugin for Filament 4 and 5.

## Upgrading

Laravel for Rust is not stable yet, and neither is this package. Before 1.0, a new minor version can change names and settings, and can need a newer framework. The [changelog](https://github.com/yousef-aman/laravel-feedback-board/blob/main/rust/CHANGELOG.md) says what to do. After every upgrade, run `laravel migrate`.

## Example

The repository has a small app with two accounts, a reporter and a developer. You sign in with one click:

```bash
git clone https://github.com/yousef-aman/laravel-feedback-board
cd laravel-feedback-board/rust
cargo run --example host
```

Then open <http://127.0.0.1:8000>. The code is in [`examples/host`](https://github.com/yousef-aman/laravel-feedback-board/tree/main/rust/examples/host).

## Security

Please report vulnerabilities privately, as the [security policy](https://github.com/yousef-aman/laravel-feedback-board/security/policy) describes, not in public issues.

## License

MIT. See [LICENSE](https://github.com/yousef-aman/laravel-feedback-board/blob/main/rust/LICENSE).
