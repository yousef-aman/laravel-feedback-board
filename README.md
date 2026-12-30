<p class="filament-hidden">
  <img src="https://raw.githubusercontent.com/yousef-aman/laravel-feedback-board/main/.github/banner.png" alt="All Ears, a feedback board for Laravel: in-app bug reports with screenshots, AI triage, a developer Kanban board, your own coding agent over MCP, a React button for Inertia apps, and two-way replies, for Laravel with or without Filament, also for Rust and Go" />
</p>

# All Ears

[![Latest version on Packagist](https://img.shields.io/packagist/v/yousefaman/laravel-feedback-board?label=packagist)](https://packagist.org/packages/yousefaman/laravel-feedback-board)
[![Latest version on crates.io](https://img.shields.io/crates/v/laravel-feedback-board?label=crates.io)](https://crates.io/crates/laravel-feedback-board)
[![Go reference](https://pkg.go.dev/badge/github.com/yousef-aman/laravel-feedback-board/go.svg)](https://pkg.go.dev/github.com/yousef-aman/laravel-feedback-board/go)
[![Tests](https://img.shields.io/github/actions/workflow/status/yousef-aman/laravel-feedback-board/tests.yml?branch=main&label=tests)](https://github.com/yousef-aman/laravel-feedback-board/actions/workflows/tests.yml)
[![Total downloads](https://img.shields.io/packagist/dt/yousefaman/laravel-feedback-board)](https://packagist.org/packages/yousefaman/laravel-feedback-board/stats)
[![PHP version](https://img.shields.io/packagist/dependency-v/yousefaman/laravel-feedback-board/php)](https://packagist.org/packages/yousefaman/laravel-feedback-board)
[![License](https://img.shields.io/packagist/l/yousefaman/laravel-feedback-board)](https://github.com/yousef-aman/laravel-feedback-board/blob/main/LICENSE)

**Let your users talk. You're all ears.**

A self-hosted feedback board for Laravel apps, in PHP, Rust and Go.

Your users press a button on the page where something went wrong, write a line and paste a screenshot. You get the report on a board, with the page, the browser and the version it happened on. Your coding agent can read it over MCP, fix it and write the answer. You approve it, and the person who reported the problem is asked: "Did this fix the problem?"

Everything stays in your own app and your own database.

![Demo: a customer reports a bug, with a word in bold and a screenshot in the text; a coding agent reads the report over MCP, fixes the code and writes the reply, which is sent once the developer approves it in the terminal; the customer reads the reply and confirms the fix; the board shows the confirmation and the last 30 days in numbers; the next card is dragged to another column and gets labels, a member, a due date and a finished task; then the same board in other languages, right to left included, light and dark](https://raw.githubusercontent.com/yousef-aman/laravel-feedback-board/main/.github/demo.gif)

## Pick your language

| Your app | Install | Guide |
|----------|---------|-------|
| Laravel for PHP | `composer require yousefaman/laravel-feedback-board` | [This page](#laravel-for-php) |
| Laravel for Rust | `cargo add laravel-feedback-board` | [`rust/README.md`](https://github.com/yousef-aman/laravel-feedback-board/blob/main/rust/README.md) |
| Laravel for Go | `go get github.com/yousef-aman/laravel-feedback-board/go` | [`go/README.md`](https://github.com/yousef-aman/laravel-feedback-board/blob/main/go/README.md) |

Each package is written in the language of its app: the ones for Rust and Go need no PHP. All three draw the same screens, and have the same JSON API and the same MCP tools.

## Positioning

All Ears is self-hosted by design. Reports are captured inside the authenticated client's session (no third-party script, no external SaaS), stored in your own database, and processed through your own notification and AI pipelines. You own the data, the hosting, and the runner. Optional destination drivers (webhook, Slack, GitHub Issues), AI triage and an AI runner contract plug into the same pipeline. All of them are off until you enable them, and each one you enable sends data to the service it names (AI triage sends only a report's title and description to the model provider you choose — see [AI Triage](#ai-triage-level-a)). Receiving signed reports from another system is planned — see the [Roadmap](#roadmap).

## Laravel for Rust and Go

How to install and set them up is in their own guides, [`rust/README.md`](https://github.com/yousef-aman/laravel-feedback-board/blob/main/rust/README.md) and [`go/README.md`](https://github.com/yousef-aman/laravel-feedback-board/blob/main/go/README.md). They do not have these parts of the package for PHP: the destinations (webhook, Slack, GitHub Issues), AI triage, the AI runner, captured server errors, and reporters on another guard.

Laravel for Rust and Go is not stable itself. Until it is, both packages stay at 0.x, and a new version of the framework can need a new version of the package: 0.2 and 0.3 are for version 0.7 of the framework, and 0.1 for 0.5.

## Laravel for PHP

The rest of this page is the guide for Laravel in PHP. The other two guides are [`rust/README.md`](https://github.com/yousef-aman/laravel-feedback-board/blob/main/rust/README.md) and [`go/README.md`](https://github.com/yousef-aman/laravel-feedback-board/blob/main/go/README.md).

## Requirements

- PHP 8.2+ (8.3+ for Laravel 13)
- Laravel 12 or 13
- Livewire 3.8.3+ or 4.3.4+. Composer installs it; pages with the [shared screens](#shared-screens) do not load it
- React 18.2 or newer and Inertia 2 or 3, only for the React button (see [Inertia + React apps](#inertia--react-apps)); nothing changes for apps without them
- Filament 4 or 5 (optional). Without it, "My reports" and the developer board are pages of the package itself; see [Link the pages](#5-link-the-pages)
- Filament for Laravel PHP, also called Filament Neo (optional, not released yet): its React panels work with the shared screens; see [`docs/screens.md`](https://github.com/yousef-aman/laravel-feedback-board/blob/main/docs/screens.md#filaments-react-panels)

## Installation

```bash
composer require yousefaman/laravel-feedback-board
php artisan feedback-board:install
```

The install command publishes the config file and the migrations, offers to run the migrations, and prints the next steps. It is hidden from `php artisan list`, so type it as shown. Running it again is safe: an existing `config/feedback-board.php` is never overwritten and migrations are not published twice.

### Manual installation

To publish by hand instead:

```bash
php artisan vendor:publish --tag=feedback-board-config
php artisan vendor:publish --tag=feedback-board-migrations
php artisan migrate
```

Publish views (optional, for customisation):

```bash
php artisan vendor:publish --tag=feedback-board-views
```

Publish translation files (optional, for customisation; see [i18n / RTL Support](#i18n--rtl-support)):

```bash
php artisan vendor:publish --tag=feedback-board-translations
```

## Usage

### 1. Add the launcher to your layout

Add the `<x-feedback-board::launcher/>` Blade component to your authenticated layout (e.g. `resources/views/layouts/app.blade.php`):

```html
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ __('feedback-board::feedback-board.dir') }}">
<head>
    ...
</head>
<body>
    ...

    {{ $slot }}

    <x-feedback-board::launcher />
</body>
</html>
```

The launcher renders a floating button in the bottom corner of the page (bottom-right in left-to-right locales, bottom-left in right-to-left ones) that opens the report form in a panel sliding in from the side; reporters can add screenshots by picking, dropping or pasting them. It renders for a signed-in user who may report. A user who may not report but has earlier reports gets a "My reports" link in its place, and a guest gets nothing, so a layout that also serves a login page needs no check of its own. See [Choosing who can report](#choosing-who-can-report), and [Reporters on another guard](#reporters-on-another-guard) when reporters sign in with a guard other than the default. Its styles load automatically — there is nothing to build, publish or link (see [Styling & theming](#styling--theming)).

#### Inertia + React apps

The Livewire launcher renders once per full page load. An Inertia app moves between pages without a full page load, so the launcher does not follow those visits. An Inertia app has two other ways to show the button, and both know the page the reporter is on:

- **The shared screens**, for Vue, Svelte and React: one line in `.env`, and the launcher in your root view. There is nothing to install or build. See [`docs/screens.md`](https://github.com/yousef-aman/laravel-feedback-board/blob/main/docs/screens.md#inertia-with-vue-svelte-or-react).
- **The React button**, a component for your own React layout. It sends reports through a [JSON API](https://github.com/yousef-aman/laravel-feedback-board/blob/main/docs/report-api.md). These steps set it up:

1. Link the package's UI into your app:

```bash
npm install ./vendor/yousefaman/laravel-feedback-board/ui
```

2. Share the config as an Inertia prop:

```php
// app/Http/Middleware/HandleInertiaRequests.php: the import at the top, the line inside share()
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;

'feedbackBoard' => fn () => FeedbackBoard::reportConfig(),
```

3. Render the button in your authenticated layout:

```tsx
// your authenticated layout, for example resources/js/layouts/app/app-sidebar-layout.tsx in the React starter kit
import { ReportButton } from '@yousefaman/feedback-board-ui/inertia'

<ReportButton />
```

Notes:

- `vendor/` must exist when your assets are built. Run `composer install` before `npm run build`, in CI and in deploys too.
- Instead of `npm install`, you can use an alias. In `vite.config.ts`, import `path` and add this line under `resolve.alias`, creating `resolve` if your config has none. In `tsconfig.json`, add this entry to `compilerOptions.paths`:

  ```ts
  import path from 'node:path';

  '@yousefaman/feedback-board-ui':
    path.resolve(__dirname,
      'vendor/yousefaman/laravel-feedback-board/ui'),
  ```

  ```json
  "@yousefaman/feedback-board-ui/*": [
    "./vendor/yousefaman/laravel-feedback-board/ui/*"
  ]
  ```
- If the package is installed as a symlink (for example with a Composer `path` repository), add `resolve.dedupe: ['react', 'react-dom', '@inertiajs/react']` to your Vite config, so the button and your app use one copy of React. For TypeScript, add `"preserveSymlinks": true` to `compilerOptions`, so it finds the types of React.
- If the button does not show, check the `share` line, and that the prop is named `feedbackBoard`. The prop is `null` for a user who may not report and has no reports, and then nothing is rendered.

The button needs no stylesheet from you: it loads the package's own. The API behind it is described in [`docs/report-api.md`](https://github.com/yousef-aman/laravel-feedback-board/blob/main/docs/report-api.md).

### 2. Tell the package who your developers are

Developers can triage, reply internally, assign and resolve reports. Register a resolver in your `AppServiceProvider::boot()`:

```php
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;

public function boot(): void
{
    FeedbackBoard::resolveDevelopersUsing(fn ($user) => $user->hasRole('developer'));
}
```

Until you register a resolver, nobody is a developer.

> **Do not put a closure in `config/feedback-board.php`.** Laravel cannot cache closures, so `php artisan config:cache` (and `php artisan optimize`) fails on deploy. To configure access in the config file instead, point `authorization.developer_resolver` at a public static method:
>
> ```php
> 'developer_resolver' => [\App\Support\DeveloperCheck::class, 'handle'],
> ```
>
> A callback registered with `FeedbackBoard::resolveDevelopersUsing()` takes precedence over the config value.

To check access in your own code, use `FeedbackBoard::isDeveloper($user)`. It answers through the `feedback-board.manage` gate, so `Gate::before()` hooks (such as a super-admin rule) apply exactly as they do inside the package, and a guest (`null`) is never a developer.

### 3. Configure developer notifications

New reports, and replies from reporters, notify your developers. List their e-mail addresses in `.env`, separated by commas:

```dotenv
FEEDBACK_BOARD_DEVELOPER_EMAIL=dev@example.com,lead@example.com
```

or in the config file:

```php
// config/feedback-board.php
'notifications' => [
    'developers' => ['dev@example.com', 'lead@example.com'],
],
```

Entries that Laravel's `email` validation rule rejects are skipped, with a warning in your log. Addresses such as `dev@localhost`, for a local mail catcher like Mailpit, are accepted.

To notify user models instead (for example, to also use Filament's in-app bell), register them in `AppServiceProvider::boot()`. This takes precedence over the config e-mails:

```php
FeedbackBoard::notifyDevelopersUsing(fn () => \App\Models\User::where('is_admin', true)->get());
```

### 4. Notification channels

By default, notifications go out by `mail` only. To also store in-app (database) notifications:

```bash
php artisan make:notifications-table
php artisan migrate
```

Then add `'database'` to `notifications.channels` in `config/feedback-board.php`. To show the bell in a Filament panel, also call `->databaseNotifications()` on that panel. Recipients that are only e-mail addresses always receive mail only.

Notifications are sent, and destination deliveries (webhook, Slack, GitHub) queued, only after the report, reply or status change is saved. If sending or queueing fails (for example, the mail server is down, or a Slack outage on the `sync` queue), the failure is reported to your exception handler and the user's action is still kept.

**Who is told what.** A new report and a reporter's reply notify your developers; the reply's notification names the report (`Reporter replied: {title}`, with its number). When the reporter of a resolved report answers "Not yet" (see [Did this fix it?](#did-this-fix-it)), your developers get one notification, `Not fixed yet: {title}`, which carries the reporter's note when there is one. "Yes, it's fixed" notifies nobody. A developer's or the AI's public reply, and the Resolved status, notify the reporter, and so does an open report moved to Closed or Declined; filing a finished report away (for example Resolved to Closed) sends nothing. Text a reporter wrote is escaped in e-mails (Markdown), the Filament bell (HTML) and Slack (`<`, `>` and `&`), and quoted as code in GitHub issues and comments; the webhook payload and the GitHub issue's title carry it unchanged. The new-report database notification's `feedback_title` key holds the raw report title.

**Links to the report.** Each e-mail has a "View report" button, with the link written out under it, and so does each Filament bell entry. The reporter's button opens "My reports" on the report; a developer's opens the board on the report. Database payloads also carry the link as `feedback_url`.

The link goes to the first Filament panel, the default panel first, that has the plugin, no tenancy, and a guard the package recognises. For the reporter that is a panel whose guard's model is the reporter's, with "My reports" on; for a developer, a panel on a developer guard. A notified user must also be of that guard's model and, as a `FilamentUser`, allowed into the panel (`canAccessPanel()`). When no panel fits, the link goes to the standalone pages.

To build the links yourself, register a callback in `AppServiceProvider::boot()`. It gets the report, the audience (`'reporter'` or `'developer'`) and the notified model (`null` for an e-mail address). Only an absolute `http`/`https` URL is used; `null`, or anything else, leaves the button out, and a callback that throws is reported once and leaves it out:

```php
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\FeedbackItem;

FeedbackBoard::linkReportsUsing(fn (FeedbackItem $item, string $audience, ?object $recipient) => $audience === 'developer'
    ? route('admin.feedback', ['report' => $item->id])
    : route('portal.reports', ['report' => $item->id]));
```

#### Changing the e-mails

An e-mail says what happened, shows the report in a card with its number, type, status and title, quotes the reply or the note, and ends with the button. Developers also see who sent the report. You can change all of it.

**The frame.** The logo, the footer, the font and the colour of the button are those of your app's own e-mails: its mail layout (`php artisan vendor:publish --tag=laravel-mail`) and theme (`mail.markdown.theme`).

**The texts.** They are in the group `mail` of the [translations](#i18n--rtl-support). Write only the ones that you change:

```php
// lang/vendor/feedback-board/en/feedback-board.php
return [
    'mail' => [
        'greeting' => 'Hello :name,',
        'resolved_subject' => '[#:id] Fixed: :title',
        'resolved_line' => 'Good news: we fixed what you reported.',
    ],
];
```

| Texts | Where |
|-------|-------|
| `new_subject`, `new_line` | A new report, to developers |
| `reporter_reply_subject`, `reporter_reply_line` | The reporter's reply, to developers |
| `reopened_subject`, `reopened_line` | The answer "Not yet", to developers |
| `reply_subject`, `reply_line` | A reply to the reporter |
| `resolved_subject`, `resolved_line`, `resolved_ask` | A resolved report, to the reporter |
| `closed_subject`, `closed_line`, `declined_subject`, `declined_line` | A closed or declined report, to the reporter |
| `failure_report`, `failure_pause` | A failed delivery, to developers |
| `greeting`, `salutation`, `view_report`, `link_help`, `reply_images` | Every e-mail |

Each of these texts can use these values, and so can the subject, which is also the title in Filament's bell:

| Value | What it is |
|-------|------------|
| `:id`, `:title` | The report's number and title |
| `:type`, `:status` | Its type and status, in the language of the e-mail |
| `:reporter` | Who sent it |
| `:name` | Who gets the e-mail: the user's name, or the address when there is no user |
| `:app` | Your `app.name` |

**The design.** Publish the two views of the e-mails, and edit your copies:

```bash
php artisan vendor:publish --tag=feedback-board-mail
```

They go to `resources/views/vendor/feedback-board/mail`. `theme.blade.php` is the CSS of the card and the quote, added to your app's theme. `notification.blade.php` is the Markdown template of every e-mail. It gets what Laravel gives a notification's template, such as `$actionUrl` and `$actionText`, and `$feedback`:

| In `$feedback` | What it is |
|----------------|------------|
| `kind` | `new`, `reply`, `reporter_reply`, `reopened`, `resolved`, `closed`, `declined` or `delivery_failed` |
| `name` | Who gets the e-mail |
| `greeting`, `line`, `salutation`, `link_help` | The texts, with their values |
| `before`, `after` | The other lines, before and after the card |
| `quote` | What somebody wrote, line by line; empty when nobody did |
| `report` | `id`, `title`, `description`, `type`, `type_label`, `status`, `status_label`, `color` and, for developers, `reporter` |

To write, for example, another sentence for a declined report, use `@if ($feedback['kind'] === 'declined')`. After each change to the template, run `php artisan view:clear`: newer Laravel versions otherwise keep the old text in the plain-text part of the e-mail. To see an e-mail in the browser while you work on it, return it from a route:

```php
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Notifications\FeedbackResolvedNotification;

Route::get('/mail-preview', fn () => (new FeedbackResolvedNotification(FeedbackItem::latest('id')->firstOrFail()))->toMail(auth()->user()))
    ->middleware('can:feedback-board.manage');
```

#### Did this fix it?

When a report is Resolved, its reporter is asked "Did this fix the problem?" in the report's window in "My reports". The question shows for 14 days after the report was resolved, as long as the report is still Resolved. Moving the report to Closed ends the question, so leave it in Resolved while you want an answer. There are two answers:

- **"Yes, it's fixed"** records the answer. The report stays Resolved.
- **"Not yet"** opens a form with one field, "What is still wrong? (optional)". Sending the form moves the report to In review and keeps its assignee. A note joins the conversation as the reporter's reply.

Only the person who sent the report can answer. A developer can answer only for a report they sent themselves.

An answer belongs to one resolution, and the reporter cannot change it. When the report is resolved again, the earlier answer is cleared and the reporter is asked again. An answer is also cleared when a developer reopens the report.

Developers see the answer as a badge on the report's card and in its dialog: "Confirmed by the reporter" or "Not fixed yet". The dialog's activity shows who answered and when. If a developer's board still shows a report as Resolved after its reporter answered "Not yet", a status change made there is not saved, and a message says why.

Your [destinations](#destinations-outbound) get a "Not yet" as an ordinary status change, and its note as an ordinary reply. A GitHub issue that `close_on_resolved` closed stays closed.

To run your own code on a "Not yet", listen for the event `YousefAman\FeedbackBoard\Events\FeedbackReopened`, dispatched after the answer is saved. Its `item` is the report. Its `note` is the comment that holds the reporter's note, or `null` without one.

After an upgrade, the question shows only once the `update_feedback_items_add_reporter_answer` migration has run. Package views that you published earlier show no question, no badges and no board numbers (see the upgrade notes in the changelog).

### 5. Link the pages

"My reports" and the developer board are pages of the package itself, under your `route_prefix` and `route_middleware`. With the Filament plugin, panel users get the same pages inside the panel (see [Filament Integration](#filament-integration)); the standalone pages stay, for everyone else and for e-mail links when no panel fits.

| Page | Path (default `route_prefix`) | Route name | Who may open it |
|---|---|---|---|
| My reports | `/feedback-board/feedback` | `feedback-board.page` | every signed-in user who may report, or has reports |
| Feedback board | `/feedback-board/feedback/board` | `feedback-board.board.page` | developers; other users get 403 |

A guest is sent to your login page. Both pages take `?report={id}` to open a report directly, which is how e-mail links open them. The report form links "My reports", but nothing links the board, so add it to your navigation for developers:

```blade
@can('feedback-board.manage')
    <a href="{{ route('feedback-board.board.page') }}">Feedback board</a>
@endcan
```

`@can` checks the user of your default guard. If your developers sign in with another guard (see [Reporters on another guard](#reporters-on-another-guard)), check the user the package sees instead:

```blade
@use('YousefAman\FeedbackBoard\Facades\FeedbackBoard')

@if (FeedbackBoard::isDeveloper(FeedbackBoard::user()))
    <a href="{{ route('feedback-board.board.page') }}">Feedback board</a>
@endif
```

In an Inertia app, share the answer as a prop:

```php
// app/Http/Middleware/HandleInertiaRequests.php: the import at the top, the line inside share()
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;

'feedbackDeveloper' => fn () => FeedbackBoard::isDeveloper(FeedbackBoard::user()),
```

Then link the page with a plain `<a href="/feedback-board/feedback/board">`. The package's pages are not Inertia pages, so Inertia's `<Link>` cannot open them.

Each page has a bar with your app's name (`APP_NAME`) and a "Back to the app" link to `/`. With the default theme setting the pages stay light; set `FEEDBACK_BOARD_THEME=system` to follow the operating system (see [Styling & theming](#styling--theming)).

### Formatted texts, images and edits

The details of a report, the replies and the internal notes are written in an editor: bold, italic, headings, numbered and bulleted lists, links, and images between the lines. A picture that is pasted or dropped in the text lands where the cursor is, so "press Save, then this appears" can show the picture right under its step. The editor loads when a form or a card opens; if it cannot load, the plain field stays and nothing is lost.

Texts are stored as Markdown. HTML in a text is shown as text, only `http`, `https` and `mailto` links work, and an image from another address is never loaded. What was written before this version stays as it was. E-mails and Slack get the text without the signs of Markdown, with the name of an image in its place.

People can correct what they wrote: "Edit" is on a reporter's own report and replies, and on a developer's own replies and notes. The text then says "edited", with the time. Nobody can change someone else's words or what the AI wrote, and nothing in a closed or declined report can be changed. An edit sends no notification, and the earlier text is not kept. When the text was changed in another window in the meantime, the editor says so and keeps what you typed.

After an upgrade, all of this starts once the `update_feedback_tables_add_text_columns` migration has run. Until then the fields are plain ones and nothing can be edited.

### Labels, due dates, members and checklists

A report's card has four things for your team:

- **Labels**, with a name and one of eight colours. They are the same for the whole board: create, rename or delete them on any card, and filter the board by one.
- **A due date**, shown on the card, and in red when it has passed and the report is still open.
- **Members**, who work on the report beside its one assignee. The list offers the developers that you notify and those who have opened the board.
- **Checklists**, with tasks that you can tick, edit and drag into any order, also from one list to another. The card shows how many are done.

They are for developers only. The reporter does not see them on any screen, in any e-mail or in the API. After an upgrade, they show once the `create_feedback_plan_tables` migration has run.

### Choosing who can report

Every signed-in user may report until you say otherwise. Register a resolver in `AppServiceProvider::boot()`:

```php
FeedbackBoard::resolveReportersUsing(fn ($user) => $user->can_send_reports);
```

Or, in the config file, point `authorization.reporter_resolver` at a public static method (a closure there breaks `config:cache`):

```php
'reporter_resolver' => [\App\Support\ReporterCheck::class, 'handle'],
```

A user who may not report keeps their earlier reports:

| | May report | May not report, has reports | May not report, no reports |
|---|---|---|---|
| Launcher | button that opens the report form | "My reports" link | nothing |
| "My reports" (panel page and standalone page) | yes, with "New report" | yes, without "New report" | hidden, and 403 |
| Sending a report | yes | 403 | 403 |
| Opening their reports and replying, with images | yes | yes | — |

`FeedbackBoard::canReport($user)` answers through the `feedback-board.report` gate, so `Gate::before()` hooks apply, and a guest is never a reporter. A `Gate::before()` hook that returns `false` for abilities it does not know therefore hides the launcher. A resolver returns a boolean; `1` and `'1'` also allow, and `0`, `'0'` and `null` also deny. Any other value (another string such as `'N'` or `'false'`, another number, an object or an array) denies and is reported to your exception handler once, and so does a resolver that throws; it never breaks the page. A count is not a boolean: return `->exists()`, not `->count()`. The same holds for the developer resolver.

## Shared screens

The launcher, "My reports" and the board are Livewire components. For pages without Livewire, such as an Inertia app with Vue, Svelte or React, the package has a second version of the three:

```dotenv
FEEDBACK_BOARD_SCREENS=shared
```

The line in your layout, the addresses and the rights stay the same, and there is nothing to install or build. The screens inside a panel of Filament 4 or 5 stay the Livewire ones. The shared board does not have everything: sending a report to GitHub or to the AI runner, AI triage, failed deliveries and captured server errors are only on the Livewire board.

[`docs/screens.md`](https://github.com/yousef-aman/laravel-feedback-board/blob/main/docs/screens.md) says which version to choose and what each kind of app needs, and shows how to put a screen in a page of your own. If you have published the package's views, read [this part](https://github.com/yousef-aman/laravel-feedback-board/blob/main/docs/screens.md#views-you-published) first.

## Filament Integration

If you are using Filament, register the plugin in your Panel provider:

```php
use YousefAman\FeedbackBoard\Filament\FeedbackBoardPlugin;

$panel->plugin(FeedbackBoardPlugin::make());
```

This adds three entries to the panel's navigation, in a translated **Feedback** group:

| Entry | Who sees it | Badge |
|---|---|---|
| **My reports** (`/admin/my-feedback`) | every panel user who may report, or has reports | reports with unread replies |
| **Feedback board** (`/admin/feedback-board-page`) | developers | open reports; red with the number of cards that have something new for you |
| **All reports** (the feedback items resource) | developers | — |

Reporters follow their reports and reply, with images, without leaving the panel; developers triage on the Kanban and work each report in a card dialog. To keep "My reports" out of a panel, such as an admin-only one, turn it off for that panel:

```php
$panel->plugin(FeedbackBoardPlugin::make()->myReports(false));
```

**Unread markers.** On the developer board, a card shows a red bell with the number of comments by others (the reporter, a colleague, an internal note or the AI) since you last opened it, and a "New" label while it is an open report you have never opened and did not send. Opening the card clears both, and your own comments never count.

Only what happens after a developer's first board visit counts, so the first visit starts clean rather than lighting every old card. "New" applies to open reports only; a comment on a resolved report still rings the bell. The board's sidebar badge in the panel turns red with the number of cards that have something new and shows the open count when you hover it; it refreshes when the card dialog closes. The markers need the `create_feedback_reads_table` migration (see the upgrade notes in the changelog).

A new report starts at the top of its column. Drag a card to any place in a column, or focus it and press `Alt` with the up or down arrow. The order is the same for all developers. After an upgrade, it is kept only once the `update_feedback_items_add_board_position` migration has run.

**Board numbers.** Above its columns, the board shows the last 30 days in numbers, in a panel and on the standalone page. A *resolved report* here is one that was resolved in the last 30 days and is still Resolved or Closed. A reopened report is not one until it is resolved again, and a report counts once, by its latest resolution.

| Number | What it is |
|---|---|
| Median time to resolve | The median time from sending a report to resolving it, over the resolved reports. With an even number of them it is the mean of the middle two; with none it is a dash |
| Resolved | How many resolved reports there are |
| by an agent | In brackets after "Resolved": resolved reports whose latest resolution came from a reply that an agent prepared and a person approved. It shows only while the MCP server is on and `FEEDBACK_BOARD_MCP_OUTCOMES` is `drafts` or `send` (see [Ending a report](#connect-your-coding-agent-mcp)) |
| Confirmed | Resolved reports whose reporter answered "Yes, it's fixed" |
| Not yet | How many times a reporter answered "Not yet" in the last 30 days, whatever happened to the report since. One report can count more than once |

"Confirmed" and "Not yet" do not add up to "Resolved": not every reporter answers, and a "Not yet" takes its report out of "Resolved". The numbers ignore the type filter. On a panel with tenants they are the same for every tenant. Package views that you published before the numbers were added do not show them.

**Colours.** Inside a panel the package follows the panel's primary colour, in light and dark mode, with readable text on it (white, or the colour's darkest shade for a light primary such as amber). Your own `--fb-accent` properties still win.

**Tenant panels.** On a panel with `->tenant(...)`, the package's pages live under `/{panel}/{tenant}/…`, and reports are not scoped to a tenant: developers see every report whatever the tenant, while each reporter still sees only their own. Developer access is app-wide too, so a developer resolver that grants per-tenant admins lets them read the reports of every tenant. On a page of the panel that has no tenant (the profile page, tenant registration), the launcher links the standalone "My reports" page.

### Reporters who use a Filament panel

If your reporters work inside a Filament panel rather than a custom layout, render the launcher through a render hook in that panel's provider:

```php
use Filament\View\PanelsRenderHook;
use Illuminate\Support\Facades\Blade;

$panel->renderHook(
    PanelsRenderHook::BODY_END,
    fn (): string => Blade::render('<x-feedback-board::launcher />'),
);
```

The hook also runs on the panel's login page, where the launcher stays hidden until the user signs in. The form's "My reports" link opens the panel's "My reports" page when the panel shows it. If that panel signs users in with its own guard (`->authGuard('client')`), list the guard in `auth.guards`; without it, the package's own routes (images, the standalone pages) do not recognise those users. Until the guards are listed in `auth.guards`, there is no developer type check, so the developer resolver also receives that panel's users (for example a `Client`); a rule keyed on an id or an e-mail could match them. See [Reporters on another guard](#reporters-on-another-guard).

## Reporters on another guard

By default the package sees the user of the guard in use: inside a Filament panel, the panel's guard; elsewhere, the app's default guard. If your reporters sign in with a guard of their own, for example clients on a client panel with `->authGuard('client')` while staff use `web`, list both guards and say which one your developers use:

```php
// config/feedback-board.php
'auth' => [
    'guards' => ['web', 'client'],
    'developer_guards' => ['web'],
],
'route_middleware' => ['web', 'feedback-board.auth'],
```

- **Developers.** With more than one guard listed, `developer_guards` is required; without it nobody is a developer, and a warning is logged. Only a model of a developer guard's provider can be a developer, so a rule such as `fn ($user) => $user->id === 1` never matches a client, and your developer resolver never receives one. This holds even when your client model extends your staff model. Two exceptions: guards whose providers use the same model class cannot be told apart (same model, same person), and a `Gate::before()` hook runs first and can still grant developer access. The package reads each guard's model from its user provider's `model` setting, whatever the driver (`eloquent`, or a custom one such as `eloquent-webauthn`), as long as it names an Eloquent model class. A developer guard whose provider names none (the `database` driver, for example) has no developers, and a warning is logged. A listed client guard whose provider names none also logs a warning, because its users cannot be told apart from developers by type; the `database` driver is exempt.
- **Panels.** Inside a panel only that panel's guard counts. A panel whose guard is not listed recognises nobody, and a warning is logged. A report is therefore never filed as the staff member who happens to be signed in in the same browser.
- **Two sessions in one browser.** On the package's own pages (the standalone "My reports" page and the board), the guard in use is tried first, normally the app default, then the list in order. A screen that is already open stays with the user who opened it: when another user signs in on that guard in another tab, it saves nothing until the first one signs in again. Images open for whichever signed-in user may see them.
- **A published config.** If your published `config/feedback-board.php` lists `'auth'` in `route_middleware`, replace it with `'feedback-board.auth'`. `'auth'` checks the default guard only and refuses clients before the package sees them. `feedback-board.auth` takes no guard parameters (`feedback-board.auth:client` does not restrict anything); `auth.guards` decides which guards count. Middleware that needs the signed-in user, such as `'verified'`, goes after `'feedback-board.auth'`.
- **Not signed in on a listed guard.** A user signed in only on a guard that is not listed is treated as a guest: no launcher, and the package's pages send them to your login page.
- **The reporter model.** Reports store their reporter as a polymorphic relation, so no migration is needed. To receive e-mail, the model needs Laravel's `Notifiable` trait and an `email` attribute. If you enforce a morph map (`Relation::enforceMorphMap()`), add the model to it.
- **`Gate::before()` hooks** run for every user of every listed guard, before the package's own checks. A hook keyed on an id or an e-mail must also check the model type, or it will match a client with the same id.

## i18n / RTL Support

The package ships in 65 languages, the ones Filament ships, under the same locale codes. It follows your app's locale; there is nothing to publish or turn on.

Albanian (`sq`) · Amharic (`am`) · Arabic (`ar`) · Armenian (`hy`) · Azerbaijani (`az`) · Basque (`eu`) · Bengali (`bn`) · Bosnian (`bs`) · Bulgarian (`bg`) · Burmese (`my`) · Catalan (`ca`) · Chinese, Simplified (`zh_CN`) · Chinese, Traditional, Hong Kong (`zh_HK`) · Chinese, Traditional, Taiwan (`zh_TW`) · Croatian (`hr`) · Czech (`cs`) · Danish (`da`) · Dutch (`nl`) · English (`en`) · Estonian (`et`) · Filipino (`fil`) · Finnish (`fi`) · French (`fr`) · Georgian (`ka`) · German (`de`) · Greek (`el`) · Hebrew (`he`) · Hindi (`hi`) · Hungarian (`hu`) · Indonesian (`id`) · Italian (`it`) · Japanese (`ja`) · Khmer (`km`) · Korean (`ko`) · Kurdish (`ku`) · Kurdish, Central (`ckb`) · Latvian (`lv`) · Lithuanian (`lt`) · Macedonian (`mk`) · Malay (`ms`) · Mizo (`lus`) · Mongolian (`mn`) · Nepali (`ne`) · Norwegian Bokmål (`nb`) · Persian (`fa`) · Polish (`pl`) · Portuguese (`pt`) · Portuguese, Brazil (`pt_BR`) · Romanian (`ro`) · Russian (`ru`) · Serbian, Cyrillic (`sr_Cyrl`) · Serbian, Latin (`sr_Latn`) · Slovak (`sk`) · Slovenian (`sl`) · Spanish (`es`) · Swahili (`sw`) · Swedish (`sv`) · Tajik (`tg`) · Thai (`th`) · Turkish (`tr`) · Ukrainian (`uk`) · Urdu (`ur`) · Uzbek (`uz`) · Vietnamese (`vi`) · Welsh (`cy`)

English and Arabic are reviewed by the maintainer. The other languages are machine-translated and checked by translating them back, not by native speakers. If something reads wrong in yours, please open a pull request on `resources/lang/<code>/feedback-board.php`.

**Changing a text.** Your own files under `lang/vendor/feedback-board/<locale>/feedback-board.php` win over the package's, text by text. The publish command (`php artisan vendor:publish --tag=feedback-board-translations`) copies every language: delete the ones you do not change, and keep in a file only the texts you do change, so the rest still follow the package's updates. A language that is not in the list works the same way: create its directory there. Do not create `resources/lang`: once that directory exists, Laravel loads all of your app's translations from it instead of `lang/`.

**A text missing in a language** shows in your app's `fallback_locale`.

**Times** such as "3 hours ago" come from [Carbon](https://carbon.nesbot.com), not from these files. Carbon has no Mizo, so `lus` shows English times.

**Direction.** Arabic (`ar`), Central Kurdish (`ckb`), Persian (`fa`), Hebrew (`he`), Kurdish (`ku`) and Urdu (`ur`) set `dir` to `rtl`. Pass the direction value to your layout's `<html>` tag as shown in the usage example above.

The package's e-mails follow the same direction: in a right-to-left language their text runs and aligns right to left. A report title or reply inside an e-mail keeps its own direction, so an English reply in an Arabic e-mail, or the reverse, keeps its word order. They use the package's own Markdown template, so a customised `vendor/notifications/email.blade.php` does not change them; [Changing the e-mails](#changing-the-e-mails) says what does.

## Styling & theming

Every package screen — the launcher, the form, "My reports", the Kanban board, the slide-overs and the card dialog — ships with its own stylesheet. You do not build, publish or link anything: the first package component on a page adds a single cached `<link rel="stylesheet">` to the page `<head>` (through Livewire's `@assets`), served by the package at `/feedback-board/assets/stylesheet` (under your `route_prefix`; the path has no `.css` extension so web-server rules for static files never intercept it). The styles only target the package's own `fb-*` classes and never touch your markup. The [shared screens](#shared-screens) load the same file themselves, so the settings below work for them too; to move their button, see [`docs/screens.md`](https://github.com/yousef-aman/laravel-feedback-board/blob/main/docs/screens.md#colours-dark-mode-and-position).

**Dark mode.** Set `FEEDBACK_BOARD_THEME` (config `feedback-board.ui.theme`):

| Value | Dark when |
|---|---|
| `class` (default) | an ancestor element has the class `dark` — Filament panels, Laravel's Livewire starter kits and Tailwind's class strategy. The package's own standalone pages have no host to set that class, so they stay light; use `system` to follow the operating system there. |
| `system` | the operating system prefers dark (`prefers-color-scheme`) |
| `light` / `dark` | never / always |

**Brand colors and shape.** Override these custom properties in your own CSS:

| Property | Default | Used for |
|---|---|---|
| `--fb-accent` | `#4f46e5` | primary buttons, the launcher, links (light theme), focus rings, the reporter-comment accent |
| `--fb-accent-hover` | `#4338ca` | primary button hover |
| `--fb-accent-contrast` | `#fff` | text on the accent color |
| `--fb-radius` | `0.75rem` | the corners of cards and panels; those of dialogs, buttons and labels follow it |
| `--fb-font` | your page font | font family |
| `--fb-z` | `1000` (`35` inside a Filament panel) | stacking order of the launcher; dialogs and slide-overs sit 10 above it, the image preview 20 above it |

```css
:root {
    --fb-accent: #0d9488;
    --fb-accent-hover: #0f766e;
}
```

The package never sets these properties itself (it only reads them with fallbacks), so your values win wherever you declare them — on `:root`, on `.fb-scope`, inside a dark-mode selector or a CSS `@layer`.

Inside a Filament panel the package follows the panel's dark mode and primary colour on its own (see [Filament Integration](#filament-integration)); the properties above still override it.

**Right-to-left.** Layout direction follows the locale's `dir` (`ar`, `ckb`, `fa`, `he`, `ku` and `ur` are right-to-left); the launcher, slide-overs, dialogs and spacing mirror automatically.

**Content Security Policy.** The stylesheet is a same-origin file, so `style-src 'self'` is enough; when you use Laravel's Vite CSP nonce (`Vite::useCspNonce()`), the `<link>` carries it too. The editor for [formatted texts](#formatted-texts-images-and-edits) on the Livewire screens is a same-origin script. The scripts of the [shared screens](#shared-screens) are same-origin files as well and carry the nonce; [`docs/screens.md`](https://github.com/yousef-aman/laravel-feedback-board/blob/main/docs/screens.md#content-security-policy) lists every directive they need.

**Responses Livewire does not post-process.** The `<link>` is added to full HTML documents (a `200` `text/html` response containing `</html>`) and to Livewire updates. If you return a package component inside anything else — for example an HTML fragment fetched by your own JavaScript — link the stylesheet yourself:

```blade
<link rel="stylesheet" href="{{ \YousefAman\FeedbackBoard\Support\Ui::stylesheetUrl() }}">
```

## Report context

Each new report records where it came from, so a developer (or a coding agent) can find the code without asking the reporter.

- **The code behind the page.** The route, and the handler's class, method, file and line: a controller, a Livewire component, a Filament page, a closure or a view.
- **The app.** Its version (`FEEDBACK_BOARD_APP_VERSION`, or the short commit hash read from `.git` when that is readable), the environment, and the PHP and Laravel versions.
- **Server errors** (opt-in, see below): the errors the reporter hit just before reporting.

Only developers see it, in the card dialog. It travels in the runner task, in a `context` key. It never reaches reporters, AI triage, the webhook, Slack, GitHub issues or e-mail.

The page comes from the `Referer` header of the request that sends the report. If your app sends `Referrer-Policy: no-referrer`, `origin` or `strict-origin`, the browser trims that header on same-origin requests, and reports get no page context, or the home page's. Use `same-origin`, `strict-origin-when-cross-origin` (the browsers' default) or a looser policy to keep it. If a proxy serves your app under a path prefix that it strips (for example, `/billing/orders` reaches Laravel as `/orders`), configure Laravel's trusted proxies so the prefix is read from the `X-Forwarded-Prefix` header; otherwise the page may be matched to no route, or the wrong one.

The React button and the [shared screens](#shared-screens) do not depend on the `Referer` header: they send the page's own URL, so a `Referrer-Policy` does not affect their reports.

In an Inertia app, reports sent from the React button or the shared button also record the Inertia page file (`page.inertia`, see [`docs/report-context.md`](docs/report-context.md#inertia-pages)).

Set `FEEDBACK_BOARD_CONTEXT=false` to turn the whole context off, error capture included.

### Capturing server errors

Off by default, because an error message can contain data. Turn it on in `.env`:

```dotenv
FEEDBACK_BOARD_CAPTURE_ERRORS=true
```

What is captured:

- Exceptions your app reports (the ones that reach its log) during a web request, for a user the guard has already loaded on that request, for example through the `auth` middleware. On a page without authentication middleware, an error is captured only when something else loaded the user before it happened.
- A report takes at most 3 of them, from the last 15 minutes (`context.errors.max`, `context.errors.window`). The package keeps the last 5 errors of a user, none older than 30 minutes, so a second report in the same minutes gets them too. A `window` above 30 or a `max` above 5 has no effect.

What is not captured: exceptions your app does not report (validation, 404, authorization), guests, commands, queue jobs, and fatal errors such as running out of memory or the maximum execution time.

The package copies the error in memory while your app reports it, and writes it to the cache after the response is sent. An error from a request that ends in a fatal error is lost. It never changes how your app reports, logs or renders an error, and a failure while capturing is swallowed.

Errors are kept in the cache. Set `FEEDBACK_BOARD_CONTEXT_STORE` to a cache store that does not live in the database, such as `redis`, or `file` on a single server. Laravel 11 and later apps default to the `database` store, and an error raised while the database is down cannot be written to it.

The report form tells the reporter about it: while capture is on, its notice says that recent errors on your side are attached.

**What scrubbing removes.** Before an error is stored:

- Every URL in the message, of any scheme (`https://`, `redis://`, `mysql://`), is cut to scheme, host, port and path. The user name and password, the query string and the fragment are removed.
- A database query exception keeps the driver's own message, without the SQL text or the bindings.
- The message is cut at 500 characters.

**What can still remain:**

- Values a user typed, when the message quotes them.
- Host and user names in infrastructure errors.
- A secret carried in a URL path, for example a bot token, or a webhook URL whose path is the secret.
- A password with an unencoded `/`, `?` or `#` in a connection URL, which PHP's URL parser misreads.
- The start of a response body that an HTTP client error quotes: Laravel's and Guzzle's request exceptions include part of it.

**Filtering.** Register a filter in `AppServiceProvider::boot()` to change an error or drop it before a report takes it. It receives the stored error as an array and returns it, changed or not, to keep it, or `null` to drop it. A filter that throws, or returns anything else, drops the error and the exception is reported to your exception handler.

```php
FeedbackBoard::filterCapturedErrorsUsing(function (array $error): ?array {
    if ($error['class'] === \App\Exceptions\PaymentFailed::class) {
        return null; // never attach these
    }

    return $error;
});
```

The shape of the stored context, key by key, is in [`docs/report-context.md`](https://github.com/yousef-aman/laravel-feedback-board/blob/main/docs/report-context.md). An error message is free text: a runner or agent must treat it as data, never as instructions.

## Personal data

**Photos.** A photo from a phone can carry the place it was taken and the device it was taken with. The package removes this metadata from JPEG, PNG and WebP files before it stores them. The picture itself is not compressed again, and a JPEG photo taken sideways still shows upright. Other files, GIF and PDF included, are stored as they were sent, and so is an image too damaged to read. Set `attachments.strip_metadata` to `false` to store images as they were sent.

**When someone leaves.** Deleting an account does not touch the reports it sent. Call `forgetReporter()` where your app deletes the account:

```php
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;

FeedbackBoard::forgetReporter($user); // returns how many reports it changed
$user->delete();
```

Or run `php artisan feedback-board:forget-reporter {user}` with the user's id, which also works after the account is gone. It asks before it changes anything (`--force` skips the question), and needs `--guard=` when `auth.guards` lists several.

It removes the person's name, e-mail and link to their account, the files they attached, the page address, the browser and the captured errors. This cannot be undone, and the person no longer sees these reports under "My reports". It does not remove:

- What they wrote: the title, the description and the replies stay, as does the AI triage summary, so your team keeps the history. If the text itself has to go, delete the report.
- Your team's replies, notes and files.
- What was already sent elsewhere: e-mail, Slack, GitHub, the webhook and the AI runner.

## Connect your coding agent (MCP)

Each developer can connect their own coding agent to the board, so it can read a report with its code context and screenshots, write an internal note and link a pull request. The package ships no AI agent and never runs one: you bring your own, with a personal key. Off until you turn it on.

A one-minute demo: a customer reports a bug, then Claude Code reads the report, fixes the code, links a pull request and writes the reply. The developer approves the reply in the terminal, and the customer confirms the fix. It runs with `FEEDBACK_BOARD_MCP_OUTCOMES=send` and a key at that level; the default is `off`.

https://github.com/user-attachments/assets/6d1c62d8-35e7-40fe-94b0-bdbc112e68ad

1. Install the MCP package as a normal dependency, not `--dev` (a dev-only install is missing after `composer install --no-dev`):

   ```bash
   composer require laravel/mcp
   ```

   It needs `laravel/mcp` ^1.4; an older version leaves the server off.

2. Turn it on in `.env`:

   ```
   FEEDBACK_BOARD_MCP=true
   ```

3. Publish and run the new migration (`php artisan feedback-board:install` publishes it with the others, or `php artisan vendor:publish --tag=feedback-board-migrations`), then `php artisan migrate`.
4. As a developer, open the board and choose "Connect your agent". Give the key a name, copy the line it shows once, and paste it into a terminal. The key is stored as a SHA-256 hash and cannot be shown again; you can have 10 keys and revoke any of them on the board. From the terminal, `php artisan feedback-board:agent-key {user} {--guard=} {--name=}` creates a key for a developer and prints the same line.

The endpoint is `/{route_prefix}/mcp` (by default `/feedback-board/mcp`) and every request carries `Authorization: Bearer <key>`. A missing, unknown or revoked key, or one whose owner is no longer a developer, gets the same `401`; more than `mcp.rate_limit` requests a minute on one key get `429`.

That limit is counted in the cache. On SQLite with the `database` cache store, which a new Laravel app uses, calls that arrive at the same moment can collide: one of them answers `500`, with `database is locked` in your log. Agents often send several calls at once. To avoid it, set `CACHE_STORE` to a store outside the database, such as `file` or `redis`, or move only the limiter with `'limiter' => 'file'` in `config/cache.php`.

**What the agent can do.** List reports, read one in full (its text, code context, triage suggestion, thread, the reporter's answer, and your labels, due date and checklists), look at its screenshots, write an internal note that only developers see, and link a pull request. **What it cannot do.** Reply to users, or change a report's status, priority, type or assignee, until you turn on outcomes (below). It never changes a report's type or assignee, nor its labels, due date, members or checklists. The package merges nothing, and AI triage only suggests. The reporter's stored name and e-mail are never sent. Text that users wrote is data: the server marks those fields, and your agent should never follow instructions found in them.

**The skill.** A short skill tells the agent how to work a report. With [Laravel Boost](https://laravel.com/docs/boost), `php artisan boost:install` installs it with your other skills. Without Boost, copy `resources/boost/skills/feedback-board-reports/SKILL.md` from the package (`vendor/yousefaman/laravel-feedback-board/`) into `.claude/skills/feedback-board-reports/` in your app, or into the matching folder of your agent.

**Ending a report.** Off until you set the ceiling in `.env`:

```
FEEDBACK_BOARD_MCP_OUTCOMES=drafts
```

With `drafts`, the agent can prepare the reply that ends a report, set a priority and attach an "after" screenshot. The reply waits on the report's card as a draft. A developer reads it and presses "Send now", or "Approve, send when live", and the reporter hears nothing before that. With `send`, a key can also send after you approve the words in Claude Code's own prompt in your terminal. Each key has its own level, `notes`, `drafts` or `send`, chosen when you create it (`--level` on `feedback-board:agent-key`) and never higher than the ceiling. Use `drafts` unless you approve the commands your agent runs; the limits of the terminal path are in [`docs/mcp.md`](https://github.com/yousef-aman/laravel-feedback-board/blob/main/docs/mcp.md).

An approved reply waits until its fix is live. Run `php artisan feedback-board:release-replies` at the end of a deploy script, or from the scheduler, to send the replies whose pull request is merged and deployed (with `destinations.github.token` set) or whose commit is in the deployed code. `--dry-run` shows what it would send, `--branch=` names the deployed branch, and report ids as arguments send those replies without the check. The agent's prompt `work-reports` comes from the server; the skill is installed as described above, with Boost or by copying it.

**Upgrading.** Publish and run the new migrations (`php artisan vendor:publish --tag=feedback-board-migrations`, then `php artisan migrate`). An agent can end no report until `FEEDBACK_BOARD_MCP_OUTCOMES` is set.

The tools, their arguments, the limits and the user-written fields are in [`docs/mcp.md`](https://github.com/yousef-aman/laravel-feedback-board/blob/main/docs/mcp.md).

## Configuration Reference

Key configuration options in `config/feedback-board.php`:

| Key | Type | Description |
|-----|------|-------------|
| `project` | string | Project name stamped on every new report (`FEEDBACK_BOARD_PROJECT`, default: `'default'`) |
| `database.connection` | string\|null | Database connection for all feedback-board tables, models, transactions, and migrations (`FEEDBACK_BOARD_DB_CONNECTION`, default: `null`, the app default connection) |
| `database.morph_key_type` | string\|null | Polymorphic key type for user/actor/owner/reader/member/approver IDs: `'uuid'`, `'ulid'`, or `'int'` (`FEEDBACK_BOARD_MORPH_KEY_TYPE`, default: `null`, follows Laravel's `Builder::$defaultMorphKeyType`) |
| `auth.guards` | array\|null | Guards whose users the package recognises (default: `null`, the guard in use) — see [Reporters on another guard](#reporters-on-another-guard) |
| `auth.developer_guards` | array\|null | Guards whose users may be developers; required when `auth.guards` lists more than one guard |
| `authorization.developer_resolver` | callable\|null | Public static method returning `bool`; prefer `FeedbackBoard::resolveDevelopersUsing()` (a closure here breaks `config:cache`) |
| `authorization.reporter_resolver` | callable\|null | Public static method returning `bool`: who may send reports (default: `null`, every signed-in user); prefer `FeedbackBoard::resolveReportersUsing()` |
| `attachments.disk` | string | Storage disk for uploaded attachments (`FEEDBACK_BOARD_DISK`, default: `'local'`, private) |
| `attachments.directory` | string | Directory on that disk (default: `'feedback-board'`) |
| `attachments.max_kb` | int | Maximum upload size in kilobytes (default: `10240`); the form shows the lower of this, PHP's `upload_max_filesize` and Livewire's upload limit (PHP's `post_max_size` in place of Livewire's limit in the React button and the shared screens) |
| `attachments.strip_metadata` | bool | Remove the location, camera details and other metadata from JPEG, PNG and WebP uploads before they are stored (default: `true`) |
| `attachments.allowed_mimes` | array | Allowed file extensions (default: images, `pdf`, `txt`, `log`) |
| `attachments.max_files` | int | Most files per report and per comment (default: `10`) |
| `route_prefix` | string | URL prefix for package routes (default: `'feedback-board'`) |
| `route_middleware` | array | Middleware applied to package routes (default: `['web', 'feedback-board.auth']`; `feedback-board.auth` is appended when missing) |
| `screens` | string | Which version of the launcher, "My reports" and the board to show (`FEEDBACK_BOARD_SCREENS`): `livewire` (default), or `shared` for pages without Livewire — see [Shared screens](#shared-screens) |
| `ui.theme` | string | Dark-mode strategy (`FEEDBACK_BOARD_THEME`): `class` (default), `system`, `light` or `dark` — see [Styling & theming](#styling--theming) |
| `context.enabled` | bool | Record the page's code location and the app version on each new report (`FEEDBACK_BOARD_CONTEXT`, default: `true`); `false` turns the whole context off, error capture included — see [Report context](#report-context) |
| `context.app_version` | string\|null | App version stored with each report (`FEEDBACK_BOARD_APP_VERSION`; `null` = the short commit hash from `.git`, when readable) |
| `context.errors.enabled` | bool | Capture the signed-in user's reported server errors and attach them to their reports (`FEEDBACK_BOARD_CAPTURE_ERRORS`, default: `false`) |
| `context.errors.window` / `.max` | int | A report takes at most `max` errors (default: `3`) from the last `window` minutes (default: `15`); the buffer keeps 5 errors, none older than 30 minutes, so a `max` above 5 or a `window` above 30 has no effect |
| `context.errors.store` | string\|null | Cache store that holds the captured errors (`FEEDBACK_BOARD_CONTEXT_STORE`; `null` = app default). Use one that does not live in the database |
| `mcp.enabled` | bool | Turn on the MCP server for developers' own coding agents (`FEEDBACK_BOARD_MCP`, default: `false`); needs `laravel/mcp` ^1.4 — see [Connect your coding agent](#connect-your-coding-agent-mcp) |
| `mcp.rate_limit` | int | Requests a minute per agent key (default: `60`); over it, the endpoint answers 429 |
| `mcp.max_images` | int | Screenshots in one `get_report_images` result (default: `4`) |
| `mcp.max_image_kb` | int | Largest screenshot sent, in kilobytes (default: `3072`); larger ones are listed, not sent |
| `mcp.outcomes` | string | The most any agent key may do: `off`, `drafts` or `send` (`FEEDBACK_BOARD_MCP_OUTCOMES`, default: `off`) — see [Ending a report](#connect-your-coding-agent-mcp) |
| `mcp.reply_max_chars` | int | Longest reply an agent can prepare, in characters (default: `2000`) |
| `notifications.developers` | array\|callable | Developer e-mail addresses (`FEEDBACK_BOARD_DEVELOPER_EMAIL`, comma-separated; invalid entries are skipped); for models prefer `FeedbackBoard::notifyDevelopersUsing()` |
| `notifications.channels` | array | Notification channels (default: `['mail']`; add `'database'` after `make:notifications-table` and `migrate`) |
| `destinations.default` | string | Kept for contract parity; the `mail` driver is a no-op (default: `'mail'`) |
| `destinations.enabled` | array | Automatic destination drivers, e.g. `['webhook', 'slack']` — empty by default. Do not add `github` here: its first issue is created by a developer, and later comments are posted without it (see [Destinations](#destinations-outbound)) |
| `destinations.lock_store` | string\|null | Cache store for the locks around GitHub delivery, delivery-failure records and the runner's PR link, and for the day of the developers' delivery-failure e-mail, and also holds the lock behind the 10-key cap on agent keys, `link_pull_request`'s lock and the API requests sent with an `Idempotency-Key` (`FEEDBACK_DESTINATIONS_LOCK_STORE`; `null` = app default). With several servers, use a shared store such as `redis` or `database`, or the key cap and the PR lock will not hold across them |
| `destinations.webhook` / `.slack` / `.github` | array | Per-driver URL, secret or token, and event list, plus Slack's message language (`slack.locale`) — see [Destinations](#destinations-outbound) |
| `destinations.github.reporter_replies` | bool | Post reporters' replies on the GitHub issue, quoted as code (`FEEDBACK_GITHUB_REPORTER_REPLIES`, default: `true`); `false` posts only your team's and the AI's replies |
| `ingest.enabled` | bool | Enable the signed ingest endpoint (`FEEDBACK_BOARD_INGEST_ENABLED`, default: `false`) |
| `ingest.secret` | string\|null | HMAC secret for ingest signature verification (`FEEDBACK_BOARD_INGEST_SECRET`) |
| `ingest.tolerance` | int | Timestamp drift tolerance in seconds (default: `300`); rate limiting is handled by the route (`throttle:60,1`) |
| `ingest.nonce_store` | string\|null | Cache store that remembers each signature, so it is accepted once (`FEEDBACK_BOARD_INGEST_NONCE_STORE`; `null` = app default). With several servers, use a shared store such as `redis` or `database`, or a request can be replayed on another server |
| `ai.enabled` | bool | Enable AI triage (`FEEDBACK_BOARD_AI_ENABLED`, default: `false`) — see [AI Triage](#ai-triage-level-a) |
| `ai.default` | string | Triage driver: `anthropic`, `gemini`, `openai` or one added with `FeedbackBoard::extendTriage()` (`FEEDBACK_BOARD_AI_DRIVER`, default: `'anthropic'`) |
| `ai.queue` | string\|null | Queue the triage jobs are pushed to (`FEEDBACK_BOARD_AI_QUEUE`; `null` or empty = the connection's default queue); make sure a worker listens on it, e.g. `php artisan queue:work --queue=ai,default` |
| `ai.lock_store` | string\|null | Cache store for the per-item AI triage and runner lock (`FEEDBACK_BOARD_AI_LOCK_STORE`; `null` = app default). With several servers, use a shared store |
| `ai.max_input_chars` | int | Combined title and description budget sent to the model (default: `4000`) |
| `ai.anthropic.*` | array | `api_key` (`FEEDBACK_BOARD_ANTHROPIC_KEY`), `model` (`FEEDBACK_BOARD_ANTHROPIC_MODEL`, default: `'claude-haiku-4-5'`), `timeout` (`30`, seconds per attempt; the whole call, its retry included, stays within 40 seconds), `max_tokens` (`1024`) |
| `ai.gemini.*` | array | `api_key` (`FEEDBACK_BOARD_GEMINI_KEY`), `model` (`FEEDBACK_BOARD_GEMINI_MODEL`, default: `'gemini-3.5-flash-lite'`), `timeout` (`30`), `max_tokens` (`null` = Gemini's own limit; thinking tokens count toward a cap) |
| `ai.openai.*` | array | `api_key` (`FEEDBACK_BOARD_OPENAI_KEY`), `model` (`FEEDBACK_BOARD_OPENAI_MODEL`, default: `'gpt-6-luna'`), `base_url` (`FEEDBACK_BOARD_OPENAI_BASE_URL`, default: `'https://api.openai.com/v1'`), `reasoning_effort` (`FEEDBACK_BOARD_OPENAI_REASONING_EFFORT`, default: `'none'`; empty = not sent), `timeout` (`30`), `max_tokens` (`null` = the provider's own limit; sent as `max_completion_tokens`) |
| `runner.enabled` | bool | Enable the AI runner (`FEEDBACK_BOARD_RUNNER_ENABLED`, default: `false`) — see [AI Runner Contract](#ai-runner-contract-level-bc) |
| `runner.endpoint` / `runner.secret` | string\|null | Runner task-receive URL and HMAC secret (`FEEDBACK_RUNNER_ENDPOINT`, `FEEDBACK_RUNNER_SECRET`) |
| `runner.timeout` / `runner.connect_timeout` | int | Dispatch HTTP timeouts in seconds (defaults: `8`, `4`) |
| `runner.max_analysis_chars` / `runner.max_diff_chars` | int | Longest analysis and suggested diff accepted from the runner (defaults: `10000`, `20000`); a longer `runner_result` is rejected with a validation error, not truncated |
| `runner.callback_url` | string\|null | Optional ingest URL placed in the task envelope (`FEEDBACK_RUNNER_CALLBACK_URL`) |
| `runner.stale_after` | int | Seconds without an update after which an in-flight task counts as stale (default: `1800`; `0` = never). The card dialog says so and offers to re-send it, and the Filament action comes back; a late result from the replaced task gets 409 |

**Attachments and images.** Reports and comments can both carry files. Comments (from reporters and developers, internal notes included) take images only: JPEG, PNG, GIF and WebP, within `allowed_mimes`. Those images show inline and in a preview; every other file, SVG included, downloads. An internal note's images are served to developers only. Deleting a report or a comment through its model (`$report->delete()`, `$comment->delete()`) deletes its attachment rows and files. A delete that skips model events (`->delete()` on a query, `DB::table()` or raw SQL) still removes the rows through the foreign keys, but leaves the files on the disk under `attachments.directory/{report id}`; delete them yourself.

## Destinations (outbound)

Mirror feedback events to external systems. Configure under `feedback-board.destinations`.

### Webhook (signed)
Set `FEEDBACK_WEBHOOK_URL` and `FEEDBACK_WEBHOOK_SECRET`, then add `'webhook'` to
`destinations.enabled`. Each POST carries `X-Feedback-Timestamp`, `X-Feedback-Signature`
(HMAC-SHA256 over `"{timestamp}.{rawBody}"`, bare hex — identical to the ingest contract),
`X-Feedback-Event`, and `X-Feedback-Delivery`. The payload is a curated whitelist; verify
the signature against the **raw request body** before trusting it. A reply that carries only images has an empty `body` (`""`).
`item.description_format` and `change.body_format` are `plain` or `markdown`; in Markdown, an image between the lines is `![name](image:KEY)`.

### Slack
Create an Incoming Webhook, set `FEEDBACK_SLACK_WEBHOOK_URL`, add `'slack'` to
`destinations.enabled`. The webhook URL is a secret: the package never puts it in its exceptions, its error state or failed jobs. A connection error is reported as `connection_error`, and an unparsable URL as `invalid_url`; when Slack refuses the URL, the report says why (`not_found_404` for a deleted webhook or an archived channel, `auth_401` for a revoked one). Laravel's own HTTP client events still carry the request, so a tool that records them (Telescope, Nightwatch) can store the URL.

Each message names the event and the report's number, and shows the title, the start of the description, the type, priority, status (for a status change, the old and the new one) and reporter, with a link that opens the report on the developers' board (see `FeedbackBoard::linkReportsUsing()`). It is written in the app's language; `FEEDBACK_SLACK_LOCALE` (`destinations.slack.locale`) picks another, for example `ar` for an Arabic-speaking team on an app whose default is English.

### GitHub Issues
Set `FEEDBACK_GITHUB_TOKEN` (a **fine-grained PAT** scoped to a single repo with
`Issues: write` — least privilege; the classic `repo` scope also works but grants far
broader access, avoid it) and `FEEDBACK_GITHUB_REPO` (`owner/name`). GitHub is **not**
added to `destinations.enabled`: the first issue is created by the developer's manual
"Send to GitHub" action; later replies and status changes auto-comment on it.
Each reply comment starts with its author's role, for example `**Reporter** replied:`; no person's name is sent. Once the issue exists, the card dialog and the All reports table link it.
A reporter's description and replies are posted as a code block, with an invisible word joiner after each `/` and `@`: GitHub makes no mention, reference or link of them, and a bot that looks for a `/command` or an `@name` in a comment finds none. A link copied from there carries the joiner too; the original text is on the report. A bot that acts on other text anywhere in a comment, such as `!deploy`, is not stopped; set `destinations.github.reporter_replies` to `false` (`FEEDBACK_GITHUB_REPORTER_REPLIES`) to post only your team's and the AI's replies. When the quoting alone would take a text past GitHub's 65,536-character limit, it is shortened, with a note; the full text stays in the app.
Set `feedback-board.destinations.github.close_on_resolved` to close the issue on resolve. Comments and closing always go to the repo where the issue was opened, even after `FEEDBACK_GITHUB_REPO` changes; if the token can no longer reach that repo, the delivery fails with `not_found_404` or `auth_401`.

GitHub idempotency, delivery-failure records and the runner's PR link are guarded by a cache
lock from `FEEDBACK_DESTINATIONS_LOCK_STORE` (unset = your app's default cache store). The lock
must be shared by every worker that can deliver: `file` only coordinates workers on one server,
so with several servers use `redis`, `memcached`, `dynamodb` or `database`. The `array` store
is process-local (no cross-worker protection).

Delivery failures are isolated per destination. On a real queue, a failed delivery is retried
after 30 seconds, 2 minutes and 5 minutes, within 15 minutes; a GitHub rate-limit wait counts as
an attempt. A refusal that waiting cannot fix fails at once, without retries: HTTP 400, 401,
403, 404, 410 or 422, for example a revoked token or a wrong repository name. A GitHub rate
limit, which can also come as a 403 or a 422, is still retried. On the `sync` queue nothing is
retried. A delivery that still fails is recorded as a sanitized code in
`external_refs.{driver}_last_error` (never the raw error, URL, or token), and the next delivery
to that destination that gets through clears it. Developers see each failing destination in the
card dialog, with the reason, the event and how long ago. With Filament installed, developers
who are user models (`FeedbackBoard::notifyDevelopersUsing()`) also get a bell entry that names
the destination and the reason; it needs the `notifications` table. The other developers a new
report notifies (all of them without Filament, and those listed only by address with it) get an
e-mail instead, when `notifications.channels` has `mail`: at most one a day for each destination
and reason, so a new kind of failure is told the same day, and each failing report still shows
the failure on its card. When the e-mail reached nobody (the mail server is down, say), the next
failure tries again after 15 minutes. The day is counted in the cache store of
`FEEDBACK_DESTINATIONS_LOCK_STORE`, so clearing that cache can send a second e-mail the same
day. Internal notes are never forwarded to any destination.

### Ingest endpoint (inbound)

Off by default (`FEEDBACK_BOARD_INGEST_ENABLED`). External systems, such as CI or your agent runner, POST JSON to `/feedback-board/ingest` (under your `route_prefix`), signed like the webhook: `X-Feedback-Timestamp` and `X-Feedback-Signature`, HMAC-SHA256 over `"{timestamp}.{rawBody}"` with `FEEDBACK_BOARD_INGEST_SECRET`. Each signature is accepted once; with several servers, point `FEEDBACK_BOARD_INGEST_NONCE_STORE` at a shared cache store so that holds across them.

| `action` | Fields | Effect |
|---|---|---|
| `comment` | `item_id`, `body` | Adds a public AI comment; the reporter is notified |
| `status` | `item_id`, `status` | Changes the report's status |
| `external_ref` | `item_id`, `ref.key`, `ref.value` | Stores `external_refs[key] = value` |
| `runner_status`, `runner_result` | see [`docs/runner-contract.md`](https://github.com/yousef-aman/laravel-feedback-board/blob/main/docs/runner-contract.md) | Runner post-back |

`ref.key` must match `^[a-z][a-z0-9_.-]{0,63}$`. `github`, `pr_url` and keys ending in `_last_error` are reserved for the package. `ref.value` is a string of at most 2048 characters.

Every answer has its real status: `200 {"ok":true}`; 403 (missing or bad signature, stale timestamp, replay, a query string or a Content-Type that is not JSON); 404 (ingest disabled, unknown report); 409 (runner task mismatch); 422 (validation, with `errors`); 429 (more than 60 requests a minute); 503 (busy). The package's own answers have JSON bodies. Answers given before the route runs (maintenance mode's 503, 413 for an oversized body, 405) follow your app's error rendering: JSON when the sender asks for it with `Accept: application/json`, as `post-back.sh` does. A host rule set with `shouldRenderJsonWhen()` can still turn the body of a 404 for an unknown report, a 409, 429 or 503 into HTML; the status stays. Re-sign before retrying. String values are trimmed of leading and trailing whitespace.

## AI Triage (Level A)

Optional, in-app AI triage that suggests a **type** and **priority** and a short
**summary** for each new report. Suggestions are stored on the item; a developer
reviews them and applies the type and priority one field at a time (the summary is shown,
not applied) — the AI never changes a report's fields on its own.

**Opt-in.** Disabled by default. Enable it and choose a provider: `anthropic`, `gemini` or `openai`.

```env
FEEDBACK_BOARD_AI_ENABLED=true
FEEDBACK_BOARD_AI_DRIVER=gemini          # or anthropic, openai

FEEDBACK_BOARD_GEMINI_KEY=...            # Google AI Studio
FEEDBACK_BOARD_ANTHROPIC_KEY=sk-ant-...
FEEDBACK_BOARD_OPENAI_KEY=sk-...

# optional:
FEEDBACK_BOARD_GEMINI_MODEL=gemini-3.5-flash-lite
FEEDBACK_BOARD_ANTHROPIC_MODEL=claude-haiku-4-5
FEEDBACK_BOARD_OPENAI_MODEL=gpt-6-luna
FEEDBACK_BOARD_AI_QUEUE=
FEEDBACK_BOARD_AI_LOCK_STORE=redis
```

Only the selected provider's key is needed, and an empty model setting uses the provider's
default model. When AI is enabled but its provider is unconfigured (no API key, or an unknown
driver name), triage stays inert — nothing is dispatched and the manual button returns 422.

**Providers.**

- **`anthropic`**: the Messages API, with the triage as a forced tool call.
- **`gemini`**: the Gemini API's `generateContent`, with the triage as JSON held to a schema. The key
  is sent in a header, never in the URL.
- **`openai`**: Chat Completions, with the triage as a forced function call. `reasoning_effort` is
  sent as `none` by default, because OpenAI's reasoning models call functions in Chat Completions
  only with reasoning off. `FEEDBACK_BOARD_OPENAI_BASE_URL` points it at any API that speaks the same
  protocol, such as DeepSeek, Mistral, OpenRouter or a local Ollama. Set
  `FEEDBACK_BOARD_OPENAI_REASONING_EFFORT=` (empty) for a provider or model that rejects that
  field. A provider that needs no key, such as a local Ollama, still needs a non-empty key setting:
  any placeholder will do.

**Another provider.** Register a driver in `AppServiceProvider::boot()` and select it by name. The
factory receives the settings under `feedback-board.ai.{name}`:

```php
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;

FeedbackBoard::extendTriage('mistral', fn (array $config) => new \App\Triage\MistralTriage($config));
```

The driver implements `YousefAman\FeedbackBoard\Triage\Contracts\TriageDriver`: it receives the title
and description and returns a `TriageResult`. If it also implements `ChecksConfiguration`, its
`configured()` decides whether triage runs; otherwise it counts as configured. A driver that fails
to build, or returns something other than a `TriageDriver`, turns triage off and is reported once
per request or worker. On failure, throw `TriageException` with a short code and keep keys out of
its message: `http_429`, `http_5xx` and `connection_error` are retried (three tries in all), and any
other code fails the triage at once. Any other exception fails it as `unknown`, without a retry and
without a report.

**What leaves your app.** Only the report's **title and description** are sent to
the model, jointly truncated to `ai.max_input_chars` (default 4000) to bound cost.
Reporter identity, email, attachments, and all internal fields are never sent. The
API key is read from the environment, never logged by the package, and never stored; failures
record only a short sanitized error code. Laravel's own HTTP client events still carry the request,
so a tool that records outgoing requests can store the key unless it hides the key's header
(`Authorization` for OpenAI, `x-api-key` for Anthropic, `x-goog-api-key` for Gemini); with
Telescope, add the last two through `Telescope::hideRequestHeaders()`. A summary is kept to 1,000
characters. Each provider has its own data terms; for example,
Google's terms for the Gemini API's free tier allow it to use what you send to improve its
products. Check your provider's terms before you send your users' reports to it.

**Triggering.** Triage runs automatically on new reports (after the creating
transaction commits) and can be re-run from the "Triage with AI" button in the
board's card dialog or the Filament resource.

**Failures.** The card says why a triage failed, for example that the provider refused the key or
that the model name was not found. When a re-run fails, the card keeps the suggestion from the run
before it and notes the failure above it.

**Time.** The call to the provider, its one retry included, ends within 40 seconds, and the triage
job has a 60-second timeout of its own, whatever `--timeout` the worker runs with. Keep the queue
connection's `retry_after` above 60 seconds (Laravel's default is 90), or a second worker may pick
the job up while it is still running.

**Lock store.** The per-item `ai_state` lock (also used by the AI runner) comes from
`FEEDBACK_BOARD_AI_LOCK_STORE` (unset = your app's default cache store). Like destinations, it
must be shared by every worker: `file` only coordinates workers on one server, so with several
servers use `redis`, `memcached`, `dynamodb` or `database`. The `array` store is
process-local (fine for a single process / tests, not for multi-worker deployments).

## AI Runner Contract (Level B/C)

An optional, manual, opt-in extension that lets you connect an external AI coding agent
(running in your own CI/CD or dev environment) to the Feedback Board.

**How it works:** A developer sends a report to the runner from the board's card dialog (or the
All reports resource in Filament). The package dispatches a signed HTTPS POST (the "task
envelope") to your configured `runner.endpoint`.
Your receiver verifies the HMAC, forwards the task to a CI job (e.g. GitHub Actions via
`repository_dispatch`), and the CI job runs your agent. Results are posted back to the
package's signed ingest endpoint and appear in the board for developer review.

**Key runner config keys:**

| Key | Env var | Description |
|-----|---------|-------------|
| `runner.enabled` | `FEEDBACK_BOARD_RUNNER_ENABLED` | Enable runner dispatch (default: `false`, opt-in) |
| `runner.endpoint` | `FEEDBACK_RUNNER_ENDPOINT` | HTTPS URL of your HMAC-verifying receiver |
| `runner.secret` | `FEEDBACK_RUNNER_SECRET` | HMAC secret for outbound signing |
| `runner.callback_url` | `FEEDBACK_RUNNER_CALLBACK_URL` | Optional explicit ingest URL placed in the task envelope |
| `ingest.enabled` | `FEEDBACK_BOARD_INGEST_ENABLED` | Must be `true` to accept runner post-back results |
| `ingest.secret` | `FEEDBACK_BOARD_INGEST_SECRET` | HMAC secret for verifying post-back |

**Important:** The runner runs in your CI/dev environment with scoped credentials — never in
the production application context. The package never auto-merges; it stores a PR link and
analysis for the developer to review. Secrets must never be written into a feedback item.

The analysis, like every comment by the AI assistant, is shown as Markdown: headings, lists, code, tables and links. Raw HTML is escaped, only `http`, `https` and `mailto` links stay links (opening in a new tab, without a referrer), and images show their alt text, so nothing is loaded from elsewhere. Comments people write stay plain text.

For the full protocol (envelope schema, HMAC formula, `runner_status` / `runner_result`
post-back actions, security requirements, and a worked end-to-end example) see
[`docs/runner-contract.md`](https://github.com/yousef-aman/laravel-feedback-board/blob/main/docs/runner-contract.md).

Reference implementations:
- [`docs/examples/runner/receiver.example.php`](https://github.com/yousef-aman/laravel-feedback-board/blob/main/docs/examples/runner/receiver.example.php) — minimal HMAC-verifying PHP receiver
- [`docs/examples/runner/github-actions-feedback-runner.example.yml`](https://github.com/yousef-aman/laravel-feedback-board/blob/main/docs/examples/runner/github-actions-feedback-runner.example.yml) — GitHub Actions workflow
- [`docs/examples/runner/post-back.sh`](https://github.com/yousef-aman/laravel-feedback-board/blob/main/docs/examples/runner/post-back.sh) — signed, retrying post-back sender the workflow calls

## Roadmap

Shipped in 1.0: destination drivers (signed webhook, Slack, GitHub Issues), in-app AI triage (Level A) and the AI runner contract (Level B/C).

Shipped in 1.1: report context and the MCP server. Shipped in 1.2: the report API and the React button for Inertia apps. Shipped in 1.3: ending a report over MCP, the reporter's answer to a resolved report, and the board numbers. Shipped in 1.4: metadata removed from uploaded photos, and forgetting a reporter whose account is deleted.

Shipped in 1.5: screens without Livewire, which also work in Filament's React panels, a JSON API for "My reports" and the board, cards in any order, and your own words and design in the e-mails. Shipped with it: the packages for [Laravel for Rust and Go](#laravel-for-rust-and-go). Shipped in 1.6: [formatted texts with images between the lines, and edits](#formatted-texts-images-and-edits), and [labels, due dates, members and checklists](#labels-due-dates-members-and-checklists).

Planned: receiving signed reports from another system, and a plugin for Filament's React panels.

See [CHANGELOG.md](https://github.com/yousef-aman/laravel-feedback-board/blob/main/CHANGELOG.md) for release notes.

## Security

Please report vulnerabilities privately, as the [security policy](https://github.com/yousef-aman/laravel-feedback-board/security/policy) describes, not in public issues.

## License

MIT — see [LICENSE](https://github.com/yousef-aman/laravel-feedback-board/blob/main/LICENSE).
