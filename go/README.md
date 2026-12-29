# All Ears for Laravel for Go

[![Latest version](https://img.shields.io/github/v/tag/yousef-aman/laravel-feedback-board?filter=go%2F*&label=version)](https://pkg.go.dev/github.com/yousef-aman/laravel-feedback-board/go?tab=versions)
[![Documentation](https://pkg.go.dev/badge/github.com/yousef-aman/laravel-feedback-board/go.svg)](https://pkg.go.dev/github.com/yousef-aman/laravel-feedback-board/go)
[![Tests](https://img.shields.io/github/actions/workflow/status/yousef-aman/laravel-feedback-board/go.yml?branch=main&label=tests)](https://github.com/yousef-aman/laravel-feedback-board/actions/workflows/go.yml)
[![License](https://img.shields.io/github/license/yousef-aman/laravel-feedback-board)](https://github.com/yousef-aman/laravel-feedback-board/blob/main/go/LICENSE)

**Let your users talk. You're all ears.**

A feedback board inside your app. Your users send reports with screenshots, and your developers answer them. Everything stays in your own database and on your own disk.

- **A report button** for every page of your app, with a form that takes files: picked, dropped or pasted.
- **Formatted texts**, with images between the lines. People can correct what they wrote.
- **"My reports"**, a page where people read the answers, reply with images, and say whether the problem is fixed.
- **A board** for developers, with six statuses, priorities, assignees, replies, internal notes and the history of each report. Labels, due dates, members and checklists help to plan the work.
- **Mail** to your developers about new reports and replies, and to the reporter about the answer.
- **A server for coding agents**, off until you turn it on. An agent reads a report, links its pull request, and prepares the reply.

There is nothing to build and no npm package to install. The screens speak 65 languages, right-to-left ones too, and have a dark mode.

The same package exists for [Laravel in PHP](https://github.com/yousef-aman/laravel-feedback-board#readme) and for [Laravel for Rust](https://github.com/yousef-aman/laravel-feedback-board/blob/main/rust/README.md).

## Requirements

- Go 1.27 or newer.
- `go.laravel.com` 0.7 with a database. The package is tested on SQLite, MySQL 8.4 and PostgreSQL 17.
- Users who sign in with Laravel's session guard, `auth.Session`, and whose model has a field `ID`. `AuthIdentifier` has to return that ID as text. With anything else there, such as a UUID of its own column, the package cannot find a user again: names are missing, and nobody gets mail. The package knows one user model. For the board, someone of another user type is a guest.
- An app at the root of its domain or subdomain. Laravel for Go makes no addresses for an app under a path such as `example.com/shop`.

## Installation

**1. Add the module.** In your code its name is `feedbackboard`.

```bash
go get github.com/yousef-aman/laravel-feedback-board/go
```

**2. Say who your users are.** Give your user model the method `FeedbackPerson`:

```go
// models/user.go
import feedbackboard "github.com/yousef-aman/laravel-feedback-board/go"

func (u User) FeedbackPerson() feedbackboard.Person {
	return feedbackboard.Person{Name: u.Name, Email: u.Email, Developer: u.IsAdmin}
}
```

`Developer` decides who sees the board, with the reports of everyone. `IsAdmin` stands for whatever your app has for that. Without it nobody is a developer.

**3. Add the package to your packages:**

```go
// bootstrap/app.go
import feedbackboard "github.com/yousef-aman/laravel-feedback-board/go"

Packages: []laravel.Package{feedbackboard.New[models.User]()},
```

**4. Print the button in your layout**, before `</body>`:

```html
{{ feedbackBoard }}
```

A guest gets no button, so a layout that also serves your sign-in page needs no check. In an Inertia app, as `laravel new` makes it, the layout is `resources/views/app.html`, and the button needs [one prop more](#inertia).

**5. Create the tables:**

```bash
laravel migrate
```

Sign in, and the button is in the corner of the page: at the right in a left-to-right language, at the left in a right-to-left one.

**Your sign-in page.** A guest who opens a page of the package is sent to the login page of your app. Laravel finds it by its name, `login`. Without a route of that name, a guest gets a plain `401`.

## The pages

| Page | Address | Route | Who may open it |
|---|---|---|---|
| My reports | `/feedback-board/feedback` | `feedback-board.page` | Everyone who may report, or has reports |
| Feedback board | `/feedback-board/feedback/board` | `feedback-board.board.page` | Developers. Others get `403` |

The form links to "My reports". Nothing links to the board, so add both to your navigation:

```html
<a href="{{ route "feedback-board.page" }}">My reports</a>
{{ if user.IsAdmin }}<a href="{{ route "feedback-board.board.page" }}">Feedback board</a>{{ end }}
```

Both take the parameter `report` to open one report. In code, that is `urls.Route(r, "feedback-board.board.page", "report", 15)`.

These are ordinary pages, not Inertia pages. In an Inertia app, link to them with `<a>`, not with `<Link>`.

## Who may report

Every signed-in user, until you say otherwise with `CannotReport`:

```go
return feedbackboard.Person{Name: u.Name, CannotReport: !u.IsCustomer}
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

Reporters can edit their own reports and replies, and developers their own replies and notes. The text then says "edited", with the time. What to know:

- Nobody can change the words of someone else or of an agent.
- A text in a closed or declined report stays as it is.
- An edit notifies nobody, and the earlier text is not kept.
- An image that is taken out of a text is deleted. A file beside the text stays.
- When the text was changed in another window in the meantime, the editor says so and keeps what was typed.

## Labels, due dates, members and checklists

The card of a report has four things for your team. They are for developers only: the reporter does not see them on any screen, in any mail or in the API.

- **Labels** have a name and one of eight colours, and are the same for the whole board. Create, rename or delete them on any card, and filter the board by one.
- **A due date** is red when it has passed and the report is still open.
- **Members** work on the report beside its one assignee. The list offers the developers of `NotifyDevelopers`, and those who have opened the board.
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

Or let your app find them, where you add the package. This wins over the variable:

```go
// bootstrap/app.go
import (
	"context"

	"go.laravel.com/model"
)

feedbackboard.New[models.User]().NotifyDevelopers(func(ctx context.Context) ([]models.User, error) {
	return model.Query[models.User]().WhereEq("is_admin", true).Get(ctx)
}),
```

A mail has the language of the page of whoever caused it. When your app knows the language of its users, give the user model the method that Laravel's own mail uses, and they get their mail in their own:

```go
// models/user.go
func (u User) PreferredLocale() string { return u.Locale }
```

A coding agent or a terminal command has no page. The mail it causes is in your app's default language (`APP_LOCALE`), unless the user model names the person's own.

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

**The design** is a view, and you edit a copy of it at `resources/views/vendor/feedback-board/mail.html`. This command makes the copy:

```bash
laravel vendor:publish feedback-board mail
```

The frame around it, with the name or logo of your app, is that of Laravel's own mails. The view gets:

| Value | What it is |
|---|---|
| `.Kind` | `new`, `reply`, `reporter_reply`, `reopened`, `resolved`, `closed` or `declined` |
| `.Name` | Who gets the mail |
| `.Greeting`, `.Line`, `.Button`, `.LinkHelp`, `.Salutation` | The texts, with their values |
| `.Quote` | What somebody wrote, line by line. It is empty when nobody did. |
| `.After` | The lines after the quote |
| `.Route` | The name of the page that shows the report: `{{ route .Route "report" .Report.ID }}` is its address |
| `.Report` | `.ID`, `.Title`, `.Description`, `.Type`, `.TypeLabel`, `.Status`, `.StatusLabel` and, for developers, `.Reporter` |
| `.Dir`, `.Align` | `rtl` or `ltr`, and the side where the lines start |

## Inertia

Print the button in the root view, after the page:

```html
<!-- resources/views/app.html -->
{{ .Body }}
{{ feedbackBoard }}
```

Inertia renders this view only once, so share what the button needs as the prop `feedbackBoard`. Every visit then tells it who is signed in and in which language:

```go
// bootstrap/app.go
func share(r *web.Request) (inertia.Props, error) {
	return inertia.Props{
		"feedbackBoard": inertia.Lazy(feedbackboard.Button),
	}, nil
}
```

The button works with React, Vue and Svelte. A report names the component of the page it was sent from.

## A screen in a page of your own

"My reports" and the board can be a part of one of your pages. `ReportsScreen` and `BoardScreen` return what the page needs:

```go
func Show(r *web.Request) *web.Response {
	reports, err := feedbackboard.ReportsScreen(r)
	if err != nil {
		return web.Fail(err)
	}

	return web.View("support", map[string]any{"Reports": reports})
}
```

```html
<!-- resources/views/support.html -->
{{ if .Reports.Config }}
<feedback-board-reports class="fb-scope">
    <script type="application/json">{{ .Reports.Config }}</script>
</feedback-board-reports>
<script type="module" src="{{ .Reports.Script }}"></script>
{{ end }}
```

`Config` is `nil` for a guest, and for someone who may not open the screen. The element of the board is `<feedback-board-kanban>`. Put only one screen on a page: both open the report that the address names, such as `/support?report=15`.

An Inertia page takes the screen as a prop, with the fields `script` and `config`.

The attribute `standalone` adds the bar of the package's own pages, and `no-heading` leaves out the title of "My reports". [`docs/screens.md`](https://github.com/yousef-aman/laravel-feedback-board/blob/main/docs/screens.md) shows the same elements in Vue and Svelte, and both screens in [a React panel of Filament](https://github.com/yousef-aman/laravel-feedback-board/blob/main/docs/screens.md#filaments-react-panels).

## Settings

| Setting | Variable | Default | |
|---|---|---|---|
| `Project` | `FEEDBACK_BOARD_PROJECT` | `default` | The name that new reports are filed under. It is only a label: apps with different users must not share these tables. |
| `Theme` | `FEEDBACK_BOARD_THEME` | `class` | When the screens are dark. See [Dark mode and colours](#dark-mode-and-colours). |
| `Attachments.Disk` | `FEEDBACK_BOARD_DISK` | `local` | The disk for the files. Use a private one: the package checks who may open a file. |
| `Context.Enabled` | `FEEDBACK_BOARD_CONTEXT` | `true` | Whether a report keeps [the code of its page and your app's version](#what-a-report-keeps). |
| `Context.AppVersion` | `FEEDBACK_BOARD_APP_VERSION` | the commit | The version to keep with a report. |
| `DeveloperEmails` | `FEEDBACK_BOARD_DEVELOPER_EMAIL` | none | Who gets the [mail](#mail) for developers, with commas between the addresses. |
| `MCP.Enabled` | `FEEDBACK_BOARD_MCP` | `false` | Whether [coding agents](#your-coding-agent) can connect. |
| `MCP.Outcomes` | `FEEDBACK_BOARD_MCP_OUTCOMES` | `off` | The most that a key allows. |
| `RoutePrefix` | | `feedback-board` | The first part of every address. |
| `Attachments.Directory` | | `feedback-board` | The folder of the files on the disk. |
| `Attachments.MaxKB` | | `10240` | The most kilobytes in one file. |
| `Attachments.MaxFiles` | | `10` | The most files in the form, and in one reply. |
| `Attachments.Extensions` | | `jpg` `jpeg` `png` `gif` `webp` `pdf` `txt` `log` | The files that a report takes. The content of a file has to match. A reply takes only the images among them. |
| `Attachments.StripMetadata` | | `true` | Whether to remove the place and the camera from images. |
| `ReportsPerMinute` | | `10` | The reports that one user may send a minute. |
| `Mail` | | `true` | Whether the package sends mail. |
| `Texts` | | none | [Texts of your own](#languages-and-texts). |
| `UserType` | | `user` | The name for your users in the `*_type` columns. |

Four more are for agents: `MCP.RequestsPerMinute` (60, for each key), `MCP.MaxImages` (4 in one answer), `MCP.MaxImageKB` (3072), and `MCP.ReplyMaxChars` (2000).

Change any of them in code:

```go
// bootstrap/app.go
feedbackboard.New[models.User](func(cfg *feedbackboard.Config) {
	cfg.Attachments.MaxFiles = 5
	cfg.Attachments.Extensions = append(cfg.Attachments.Extensions, "csv")
}),
```

An app does not start with a value that a setting cannot have, and the message names it:

```text
config: FEEDBACK_BOARD_THEME is set to "blue", which isn't one of class, system, light, dark
```

Nor does it start with settings that cannot work, such as a disk that your app does not have, or a limit of 0. The message names all of them at once:

```text
feedbackboard: Attachments.Disk is "s4", but the app has no disk with that name
feedbackboard: Attachments.MaxFiles must be at least 1
```

## Your coding agent

Each developer can connect their own coding agent, such as Claude Code, to the board. It reads a report with its screenshots, its checklists and the code behind its page, writes a note for the team, and links the pull request. The package has no AI of its own. It is off until you turn it on:

```go
// bootstrap/app.go
import (
	feedbackboard "github.com/yousef-aman/laravel-feedback-board/go"
	"github.com/yousef-aman/laravel-feedback-board/go/mcp"
)

feedbackboard.New[models.User](func(cfg *feedbackboard.Config) {
	cfg.MCP.Server = mcp.Server
}),
```

```ini
FEEDBACK_BOARD_MCP=true
```

The server is a package of its own, so an app without agents does not compile it. An app with the variable and without that line does not start, and says why.

Then open the board as a developer and choose "Connect your agent". You get a key and a line for your terminal, and see them only once:

```bash
claude mcp add --transport http feedback-acme https://acme.test/feedback-board/mcp --header "Authorization: Bearer fbk_…"
```

The console makes a key too, for the user with this ID: `laravel feedback-board:agent-key 1 --name=Laptop --level=notes`. Treat a key like a password: it reads every report. A developer has at most 10, and revokes them on the board.

**What a key allows** is its level, and never more than `FEEDBACK_BOARD_MCP_OUTCOMES`:

| Level | Needs | The agent may |
|---|---|---|
| `notes` | `off`, the default | Read reports, write internal notes, and link pull requests. |
| `drafts` | `drafts` | Also set a priority, and prepare the reply that ends a report. A developer reads it on the board and sends it. |
| `send` | `send` | Also send that reply, once you approve its words in Claude Code's own prompt. This needs Claude Code 2.1.353 or later. |

Use `drafts` unless you approve the commands that your agent runs.

An approved reply can wait until its fix is live. Send those replies at the end of each deployment, or from the board:

```bash
./app feedback-board:release-replies
```

It asks `git` whether the commit of a reply is in the code that your program was built from. A server without the repository can't tell for older commits, so name the reports there: `./app feedback-board:release-replies 15`. `--dry-run` only shows what it would send.

The server also gives the agent a prompt, `work-reports`, and a short skill that says how to work a report. An agent never changes the type, the assignee, the labels, the due date, the members or the checklists of a report, merges nothing, and does not get the reporter's name and address. What users wrote is marked as data for it, not as instructions. [`docs/mcp.md`](https://github.com/yousef-aman/laravel-feedback-board/blob/main/docs/mcp.md) has the tools, their limits, and the limits of an approval in a terminal. They are the same in all three packages.

## Limits

Each user has these limits. Above them the answer is `429`.

| | A minute |
|---|---|
| Reports | 10, or `ReportsPerMinute` |
| Replies, and answers to "Did this fix the problem?", together | 20 |
| Files added to reports and comments, together | 60 |

They are Laravel's token buckets, not windows. After 10 reports in a row, one more is possible every 6 seconds.

A file above `MaxKB` is refused with a message that names it. A request above 16 MB is stopped earlier, by the framework's own limit, with `413`. With a `MaxKB` above that, the package raises the limit on its own routes.

A file has five minutes to arrive, so that a slow connection can send one. Every other request has Laravel's 30 seconds.

## Several servers

- **The cache.** The package keeps its limits and locks in your default cache store. The locks make sure that a repeated request creates nothing twice. With more than one server or process, that store has to be `database` or `redis`. A new app has `CACHE_STORE=database`; without the variable, it is `memory`, which each process has for itself. The `discard` store limits and locks nothing.
- **The files.** `Attachments.Disk` has to be one that all servers share, such as `s3`.

## Languages and texts

The screens follow the language of the request, the one that `lang.WithLocale` chose. A language without its own file is looked for without its region, then in `APP_FALLBACK_LOCALE`, then in English.

The form, "My reports" and the board keep the language of the page they were opened on. Their requests carry it in a signed address, and it wins over a middleware of your app that sets another one.

To change texts, or to add a language, put files such as `en.json` in a folder of your app. They have the shape of [the package's own](https://github.com/yousef-aman/laravel-feedback-board/tree/main/go/lang), and need only the texts that differ:

```json
{ "launcher": "Tell us", "form": { "submit": "Send" } }
```

Then embed the folder, and give it to the package:

```go
// lang/feedback-board/texts.go
package feedbackboardtexts

import "embed"

//go:embed *.json
var Files embed.FS
```

```go
// bootstrap/app.go
import feedbackboardtexts "app/lang/feedback-board"

feedbackboard.New[models.User](func(cfg *feedbackboard.Config) {
	cfg.Texts = feedbackboardtexts.Files
}),
```

The messages of failed validation, such as "The title field is required.", are Laravel's. They come from your app's language files: `laravel lang:publish ar` writes them to `lang/ar.json`, ready to translate.

## Dark mode and colours

| `Theme` | Dark when |
|---|---|
| `class` | An element around the screen has the class `dark`. The package's own pages have no such element, and stay light. |
| `system` | The reader's operating system is. |
| `light` | Never. |
| `dark` | Always. |

When people choose a theme in your app, set it for each request, in a middleware of the `Web` group:

```go
// bootstrap/app.go
m.Web.Append(web.MiddlewareFunc(chooseTheme))

func chooseTheme(r *web.Request, next web.Next) *web.Response {
	if theme, err := r.Cookie("theme"); err == nil {
		r = r.WithContext(feedbackboard.WithTheme(r, theme.Value))
	}

	return next(r)
}
```

Colours, corners and the font are CSS properties, such as `--fb-accent`. The [list](https://github.com/yousef-aman/laravel-feedback-board#styling--theming) is the same for all three packages, and so is [how to move the button](https://github.com/yousef-aman/laravel-feedback-board/blob/main/docs/screens.md#colours-dark-mode-and-position):

```css
:root {
    --fb-accent: #0d9488;
    --fb-accent-hover: #0f766e;
}
```

The scripts and the stylesheet come from your app's own address, under `/vendor/feedback-board/`. With a nonce from `vite.WithCSPNonce`, the button and the package's pages carry it.

## What a report keeps

A report keeps the address of the page it was sent from, and the browser. So that a developer finds the code without asking, it also keeps the route and its handler, the Inertia component, your app's version and environment, and the versions of Go and of the framework. Only developers see any of it. `FEEDBACK_BOARD_CONTEXT=false` turns the second part off.

The version is the short hash of the commit that `go build` puts into the program. `go run` puts none there, and neither does a build without the `.git` folder, as in many Docker images. Set `FEEDBACK_BOARD_APP_VERSION` in your deployment then.

## Events

| Event | When |
|---|---|
| `events.Created` | Someone sent a report. |
| `events.Replied` | A report got a reply, or a note between developers (`Internal`). |
| `events.StatusChanged` | A report got another status. |
| `events.Reopened` | A reporter answered that the problem is still there. |

They carry the ids of what changed, and are heard once the change is saved:

```go
// listeners/count_fixed_reports.go
package listeners

import (
	"context"
	"time"

	"github.com/yousef-aman/laravel-feedback-board/go/events"
	"go.laravel.com/cache"
)

func CountFixedReports(ctx context.Context, e events.StatusChanged) error {
	if e.To != events.StatusResolved {
		return nil
	}
	_, err := cache.IncrementOrAdd(ctx, "fixed-reports", 1, 30*24*time.Hour)

	return err
}
```

Add it to your listeners as `laravel.Listen(CountFixedReports)`.

## Personal data

**Photos.** A photo from a phone can carry the place it was taken and the device. The package removes that from JPEG, PNG and WebP files before it stores them. The picture itself is not compressed again. A damaged picture that the package cannot read is stored as it was sent. Other files are stored as they were sent. `Attachments.StripMetadata = false` turns this off.

A report keeps the name and the e-mail address that its reporter had when they sent it. Developers see them, and other reporters never do.

**When someone leaves.** Deleting an account does not touch the reports it sent. Remove the person from them with the ID of the user, which also works after the account is gone:

```bash
laravel feedback-board:forget-reporter 15
```

The command asks before it changes anything, and `--force` skips the question. When nobody answers, as in a scheduled task, it changes nothing and ends with the exit code 1. In code, the first line does the same, and the second deletes a report with its conversation and files:

```go
changed, err := feedbackboard.ForgetReporter(ctx, user.AuthIdentifier())
found, err := feedbackboard.DeleteReport(ctx, reportID)
```

`changed` is the number of the person's reports, and `found` is whether the report was there. Neither function can be undone, and neither sends an event or a mail. Forgetting someone removes their name, their address and the link to their account, the files they attached, the address of the page and the browser. What stays:

- What they wrote: the title, the description and the replies. If the text has to go too, delete the report.
- The replies, notes and files of your developers, and the code of the page.
- Mail that was already sent.

A reply or a file that the person is sending at that moment is refused. A new report that was already on its way can still arrive after the call, with their name. To be certain, call the function once more a minute later: a call that finds no report changes nothing.

## The JSON API

The screens use a JSON API that your own code can use too. It is the same in all three packages: [`docs/report-api.md`](https://github.com/yousef-aman/laravel-feedback-board/blob/main/docs/report-api.md).

## What it does not have

These are only in the package for PHP: sending reports to GitHub, Slack or a webhook, AI triage, the AI runner, captured server errors, notifications inside your app, reporters on a second guard, and the plugin for Filament 4 and 5.

## Upgrading

Laravel for Go is not stable yet, and neither is this package. Before 1.0, a new minor version can change names and settings, and can need a newer framework. The [changelog](https://github.com/yousef-aman/laravel-feedback-board/blob/main/go/CHANGELOG.md) says what to do. After every upgrade, run `laravel migrate`.

## Example

The repository has a small app with two accounts, a reporter and a developer. You sign in with one click, and the mail that the package sends is written to the terminal:

```bash
git clone https://github.com/yousef-aman/laravel-feedback-board
cd laravel-feedback-board/go
go run ./example
```

Then open <http://127.0.0.1:8000>. The code is in [`example`](https://github.com/yousef-aman/laravel-feedback-board/tree/main/go/example).

## Security

Please report vulnerabilities privately, as the [security policy](https://github.com/yousef-aman/laravel-feedback-board/security/policy) describes, not in public issues.

## License

MIT. See [LICENSE](https://github.com/yousef-aman/laravel-feedback-board/blob/main/go/LICENSE).
