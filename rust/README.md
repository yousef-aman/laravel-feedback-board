# All Ears for Laravel for Rust

[![Latest version on crates.io](https://img.shields.io/crates/v/laravel-feedback-board)](https://crates.io/crates/laravel-feedback-board)
[![Documentation](https://img.shields.io/docsrs/laravel-feedback-board)](https://docs.rs/laravel-feedback-board)
[![Tests](https://img.shields.io/github/actions/workflow/status/yousef-aman/laravel-feedback-board/rust.yml?branch=main&label=tests)](https://github.com/yousef-aman/laravel-feedback-board/actions/workflows/rust.yml)
[![License](https://img.shields.io/crates/l/laravel-feedback-board)](https://github.com/yousef-aman/laravel-feedback-board/blob/main/rust/LICENSE)

**Let your users talk. You're all ears.**

A feedback board inside your app. Your users send reports with screenshots, and your developers answer them. Everything stays in your own database and on your own disk.

- **A report button** for every page of your app, with a form that takes files: picked, dropped or pasted.
- **Formatted texts**, with images between the lines. People can correct what they wrote.
- **"My reports"**, a page where people read the answers, reply with images, and say whether the problem is fixed.
- **A board** for developers, with six statuses, priorities, assignees, replies, internal notes and the history of each report. Labels, due dates, members and checklists help to plan the work.
- **Mail** to your developers about new reports and replies, and to the reporter about the answer.
- **Your coding agent**, such as Claude Code, can read reports, write notes and link pull requests. It connects over MCP, and is off until you turn it on.

There is nothing to build and no npm package to install. The screens speak 65 languages, right-to-left ones too, and have a dark mode.

The same package exists for [Laravel in PHP](https://github.com/yousef-aman/laravel-feedback-board#readme) and for [Laravel for Go](https://github.com/yousef-aman/laravel-feedback-board/blob/main/go/README.md).

## Requirements

- Rust 1.99 or newer.
- `laravel-rust` 0.7 (for 0.5, use version 0.1 of this package) with a database driver: `database-sqlite`, `database-mysql` or `database-postgres`. An app that has a database has one already. The package chooses none for you, and the framework does not compile without one.
- Users who sign in with Laravel's session guard. The package knows one user model and one guard.

## Installation

**1. Add the crate.** In your code its name is `feedback_board`.

```bash
cargo add laravel-feedback-board
```

For [coding agents](#your-coding-agent), add it with `--features mcp`.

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

A guest gets no button, so a layout that also serves your sign-in page needs no check. In an Inertia app that `laravel new` made, the layout is `resources/views/app.html`, and the button needs [one more prop](#inertia).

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

## Formatted texts and edits

The details of a report, the replies and the internal notes are written in an editor: bold, italic, headings, lists, links, and images between the lines. A picture that is pasted or dropped in the text lands where the cursor is. If the editor cannot load, a plain field stays.

Texts are stored as Markdown. HTML in a text is shown as text, only `http`, `https` and `mailto` links work, and an image from another address is never loaded.

Reporters can edit their own reports and replies, and developers their own replies and notes. The text then says "edited", with the time.

- Nobody can change the words of someone else or of an agent.
- A text in a closed or declined report stays as it is.
- An edit sends no mail and no event, and the earlier text is not kept.
- An image that is taken out of a text is deleted. A file beside the text stays.
- When the text was changed in another window in the meantime, the editor says so and keeps what was typed.

## Labels, due dates, members and checklists

The card of a report has four things for your team. They are for developers only: the reporter does not see them on any screen, in any mail or in the API.

- **Labels** have a name and one of eight colours, and are the same for the whole board. Create, rename or delete them on any card, and filter the board by one.
- **A due date** is red when it has passed and the report is still open.
- **Members** work on the report beside its one assignee. The list offers the developers of [`notify_developers`](#mail), and those who have opened the board.
- **Checklists** have tasks to tick, edit, and drag into any order, also from one list to another. The card shows how many are done.

## Mail

| Who gets mail | When |
|---|---|
| Your developers | Someone sent a report, replied to their own report, or answered that the problem is still there. |
| The reporter | Their report got a reply that they may read, was resolved, or was closed or declined while it was open. |

Nobody gets mail about what they did themselves, and nobody gets an internal note by mail. One event is one mail to an address.

List the addresses of your developers in `.env`, with commas between them:

```ini
FEEDBACK_BOARD_DEVELOPER_EMAIL=omar@example.com,dana@example.com
```

Or let your app find them, where you add the provider. This wins over the variable:

```rust
FeedbackBoard::<User>::new()
    .notify_developers(|| User::query().filter(User::is_admin.eq(true)).get())
```

A mail has the language of the page of whoever caused it. When your app knows the language of its users, name it, and they get their mail in their own:

```rust
Person::new(&self.name)
    .email(&self.email)
    .locale(&self.locale)
```

A coding agent or a terminal command has no page. The mail it causes is in your app's default language (`APP_LOCALE`), unless you named the person's own.

**Your mailer.** A new app has the mailer `log`, which writes mail to the log and delivers nothing. Choose a real one with `MAIL_MAILER`. The mail goes out in the background, without a queue worker. If that fails, the error is in your log, the change itself is kept, and the mail is not sent again. The link in a mail starts with your `APP_URL`.

### Changing the mails

A mail says what happened, shows the report in a card, quotes the reply or the note, and ends with a button to the report. Developers also see who sent it. A formatted text comes without the signs of Markdown, with the name of an image in its place.

**The texts** are in the group `mail` of the [texts that you can change](#languages-and-texts). `new`, `reporter_reply` and `reopened` go to your developers, and `reply`, `resolved`, `closed` and `declined` to the reporter. Each has a `_subject` and a `_line`:

```json
{
  "mail": {
    "greeting": "Hello :name,",
    "resolved_subject": "[#:id] Fixed: :title",
    "resolved_line": "Good news: we fixed what you reported."
  }
}
```

Every text of a mail can use these values:

| Value | What it is |
|---|---|
| `:id`, `:title` | The report's number and title. |
| `:type`, `:status` | Its type and its status, in the language of the mail. |
| `:reporter` | Who sent it. |
| `:name` | Who gets the mail: their name, or their address when they have none. |
| `:app` | Your `APP_NAME`. |

Only the last line, "All rights reserved.", is Laravel's: it comes from your app's language files, like the messages of failed validation.

**The design** is a template of your own at `resources/views/vendor/feedback-board/mail.html`. Start with a copy of the [package's](https://github.com/yousef-aman/laravel-feedback-board/blob/main/rust/resources/views/mail.html). The frame around it, with the name or logo of your app, is that of Laravel's own mails. The template gets:

| Value | What it is |
|---|---|
| `kind` | `new`, `reply`, `reporter_reply`, `reopened`, `resolved`, `closed` or `declined` |
| `name` | Who gets the mail |
| `greeting`, `line`, `button`, `link_help`, `salutation` | The texts, with their values |
| `quote` | What somebody wrote, line by line. It is empty when nobody did. |
| `after` | The lines after the quote |
| `url` | The address of the report |
| `report` | `id`, `title`, `description`, `type`, `type_label`, `status`, `status_label` and, for developers, `reporter` |
| `dir` | `rtl` or `ltr` |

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
| `project` | `FEEDBACK_BOARD_PROJECT` | `default` | The name that new reports are filed under. It is only a label: apps with different users must not share these tables. |
| `theme` | `FEEDBACK_BOARD_THEME` | `class` | When the screens are dark. See [Dark mode and colours](#dark-mode-and-colours). |
| `disk` | `FEEDBACK_BOARD_DISK` | `local` | The disk for the files. Use a private one: the package checks who may open a file. |
| `context` | `FEEDBACK_BOARD_CONTEXT` | `true` | Whether a report keeps [the code of its page and your app's version](#what-a-report-keeps). |
| `app_version` | `FEEDBACK_BOARD_APP_VERSION` | the commit | The version to keep with a report. |
| `developer_emails` | `FEEDBACK_BOARD_DEVELOPER_EMAIL` | none | Who gets the [mail](#mail) for developers, with commas between the addresses. |
| `mail` | | `true` | Whether the package sends mail. |
| `route_prefix` | | `feedback-board` | The first part of every address. |
| `directory` | | `feedback-board` | The folder of the files on the disk. |
| `max_kb` | | `10240` | The most kilobytes in one file. |
| `max_files` | | `10` | The most files in the form, and in one reply. |
| `extensions` | | `jpg` `jpeg` `png` `gif` `webp` `pdf` `txt` `log` | The files that a report takes. The content of a file has to match. A reply takes only the images among them. |
| `strip_metadata` | | `true` | Whether to remove the place and the camera from images. |
| `reports_per_minute` | | `10` | The reports that one user may send a minute. |
| `user_type` | | `user` | The name for your users in the `*_type` columns. |

The first six come from the environment. Change any of them in code:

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

Nor does it start with settings that cannot work, such as a disk that your app does not have, or a limit of 0. The message names all of them at once:

```text
the settings of the feedback board are invalid:
  - `disk` is `s4`, but the application has no disk with that name
  - `max_files` must be at least 1
```

The settings for [coding agents](#your-coding-agent) are in `McpSettings`, and change the same way:

| Setting | Variable | Default | |
|---|---|---|---|
| `enabled` | `FEEDBACK_BOARD_MCP` | `false` | Whether agents can connect. Needs the feature `mcp`. |
| `outcomes` | `FEEDBACK_BOARD_MCP_OUTCOMES` | `off` | The most that any key may do: `off`, `drafts` or `send`. |
| `requests_per_minute` | | `60` | The requests that one key may send a minute. |
| `max_images` | | `4` | The most screenshots in one answer. |
| `max_image_kb` | | `3072` | The most kilobytes of a screenshot in an answer. A larger one is only named. |
| `reply_max_chars` | | `2000` | The most characters in a reply that an agent prepares. |

## Your coding agent

Each developer can connect their own coding agent, such as Claude Code, to the board. It reads a report with its screenshots, its checklists and the code behind its page, writes a note for the team, and links the pull request. The package has no AI of its own. The server for agents is the feature `mcp` of the crate, so an app without agents does not compile it:

```bash
cargo add laravel-feedback-board --features mcp
```

```ini
FEEDBACK_BOARD_MCP=true
```

An app with the variable and without that feature does not start, and says why.

Then open the board as a developer and choose "Connect your agent". You get a key and a line for your terminal, and see them only once:

```bash
claude mcp add --transport http feedback-acme https://acme.test/feedback-board/mcp --header "Authorization: Bearer fbk_..."
```

The console makes a key too, for the user with this id: `laravel feedback-board:agent-key 1 --name=Laptop --level=notes`. Treat a key like a password: it reads every report. The database keeps only its hash. A developer has at most 10 keys, and revokes them on the board. A key also stops when its owner is no longer a developer.

**What a key allows** is its level, and never more than `FEEDBACK_BOARD_MCP_OUTCOMES`:

| Level | Needs | The agent may |
|---|---|---|
| `notes` | `off`, the default | Read reports, write internal notes, and link pull requests. |
| `drafts` | `drafts` | Also set a priority, and prepare the reply that ends a report, with an image. A developer reads it on the board and sends it. |
| `send` | `send` | Also send that reply, once you approve its words in Claude Code's own prompt. |

`send` trusts the developer's computer. The server does not see who approved a reply. It only sees that the client calls itself Claude Code 2.1.353 or later, the versions that ask first. The replies of every other client stay drafts. Use `drafts` unless you approve the commands that your agent runs.

**A prepared reply** is one mail to the reporter: it says how the report ended, and carries the reply. An approved reply can wait until its fix is live. Send those replies at the end of each deployment, or from the board:

```bash
laravel feedback-board:release-replies
```

The command needs the feature `mcp`, and agents that may prepare replies. It asks `git` whether the commit of a reply is in the code of the folder it runs in. A server that has only the program cannot tell, so name the reports there: `./your-app feedback-board:release-replies 15`. A reply that fails does not stop the others: it stays, and the error is in your log. `--dry-run` only shows what the command would send.

**The skill.** The server gives the agent the prompt `work-reports`, and a short skill that says how to work a report. Claude Code does not ask servers for skills yet, so copy [`feedback-board-reports`](https://github.com/yousef-aman/laravel-feedback-board/tree/main/rust/resources/skills) into the folder `.claude/skills` of your project.

**Behind a proxy**, name it with `middleware.trust_proxies([...])` in `with_middleware`. An agent adds an image through a link that works once, and an IP address may use 10 of them a minute. Behind a proxy that your app does not trust, everyone has the same address and shares these 10.

An agent never changes the type, the assignee, the labels, the due date, the members or the checklists of a report, merges nothing, and does not get the reporter's name and address. What users wrote is marked as data for it, not as instructions. [`docs/mcp.md`](https://github.com/yousef-aman/laravel-feedback-board/blob/main/docs/mcp.md) has the tools, their limits, and the limits of an approval in a terminal. They are the same in all three packages.

## Limits

Each user has these limits. Above them the answer is `429`.

| | A minute |
|---|---|
| Reports | 10, or `reports_per_minute` |
| Replies, answers to "Did this fix the problem?", and edits, together | 20 |
| Files added to reports and comments, together | 60 |

They are Laravel's token buckets, not windows. After 10 reports in a row, one more is possible every 6 seconds.

A file above `max_kb` is refused with a message that names it. A request above 16 MB is stopped earlier, by the framework's own limit, with `413`. With a `max_kb` above that, the package raises the limit on its own routes.

A file has five minutes to arrive, so that a slow connection can send one. Every other request has Laravel's 30 seconds.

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

**Photos.** A photo from a phone can carry the place it was taken and the device. The package removes that from JPEG, PNG and WebP files before it stores them. The picture itself is not compressed again. A damaged picture that the package cannot read is stored as it was sent. Other files are stored as they were sent. `strip_metadata = false` turns this off.

A report keeps the name and the e-mail address that its reporter had when they sent it. Developers see them, and other reporters never do.

**When someone leaves.** Deleting an account does not touch the reports it sent. Remove the person from them with the id of the user, which also works after the account is gone:

```bash
laravel feedback-board:forget-reporter 15
```

The command asks before it changes anything, and `--force` skips the question. When nobody answers, as in a scheduled task, it changes nothing and ends with the exit code 1. In code, the first line does the same, and the second deletes a report with its conversation and files:

```rust
feedback_board::forget_reporter(user_id).await?;
feedback_board::delete_report(report_id).await?;
```

Neither can be undone, and neither sends an event or a mail. Forgetting someone removes their name, their address and the link to their account, the files they attached, the address of the page and the browser. What stays:

- What they wrote: the title, the description and the replies. If the text has to go too, delete the report.
- The replies, notes and files of your developers, and the code of the page.
- Mail that was already sent.

A reply or a file that the person is sending at that moment is refused. A new report that was already on its way can still arrive after the call, with their name. To be certain, call the function once more a minute later: a call that finds no report changes nothing.

## The JSON API

The screens use a JSON API that your own code can use too. It is the same in all three packages: [`docs/report-api.md`](https://github.com/yousef-aman/laravel-feedback-board/blob/main/docs/report-api.md).

## What it does not have

These are only in the package for PHP: sending reports to GitHub, Slack or a webhook, AI triage, the AI runner, captured server errors, notifications inside your app, reporters on a second guard, and the plugin for Filament 4 and 5.

## Upgrading

Laravel for Rust is not stable yet, and neither is this package. Before 1.0, a new minor version can change names and settings, and can need a newer framework. The [changelog](https://github.com/yousef-aman/laravel-feedback-board/blob/main/rust/CHANGELOG.md) says what to do. After every upgrade, run `laravel migrate`.

## Example

The repository has a small app with two accounts, a reporter and a developer. You sign in with one click, the mail that the package sends is written to the terminal, and the developer can connect a coding agent:

```bash
git clone https://github.com/yousef-aman/laravel-feedback-board
cd laravel-feedback-board/rust
cargo run --example host --features mcp
```

Then open <http://127.0.0.1:8000>. The code is in [`examples/host`](https://github.com/yousef-aman/laravel-feedback-board/tree/main/rust/examples/host).

## Security

Please report vulnerabilities privately, as the [security policy](https://github.com/yousef-aman/laravel-feedback-board/security/policy) describes, not in public issues.

## License

MIT. See [LICENSE](https://github.com/yousef-aman/laravel-feedback-board/blob/main/rust/LICENSE).
