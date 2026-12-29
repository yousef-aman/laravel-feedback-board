# Changelog

All notable changes to `yousefaman/laravel-feedback-board` are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.6.1] - 2026-12-29

Both fixes are for the Livewire screens. There are no migrations and no settings to change.

### Fixed

- **The report form and the image preview take the focus on a busy computer too.** When the browser was slow to draw, the focus stayed on the page behind them, so typing and screen readers did not reach the opened dialog.
- **A request that fails no longer leaves an error in the browser's console with Livewire 4**, for example when the session has ended or the connection is lost while a reply is written. The message for the person was already shown, and what they typed stays.

### Upgrading

- If you published the package's views, delete your copies or publish them again (`php artisan vendor:publish --tag=feedback-board-views --force`) and re-apply your changes, to get these fixes.

## [1.6.0] - 2026-12-29

**After this upgrade, run the two new migrations** (see "Upgrading" below). Nothing breaks before that, but the new features do not show.

### Added

- **Formatted texts.** The details of a report, the replies and the internal notes are written in an editor with bold, italic, headings, numbered and bulleted lists and links, on the Livewire screens, the shared screens and the React button. Texts are stored as Markdown; HTML in them is shown as text. Older texts and texts from an API client that sends no `format` stay plain, so a `*` or a `1.` in them does not turn into formatting. The editor loads only when a form or a card opens, and the plain field stays when it cannot load.
- **Images between the lines.** Paste or drop a picture where the cursor is, for example under a numbered step. In the text it is `![name](image:KEY)`, where the key belongs to a file of the same report or comment. An image from any other address is never loaded.
- **Edits.** Reporters can correct their own report and replies, and developers their own replies and notes. An edited text says so, with the time. Nobody can change someone else's words or what the AI wrote, a closed or declined report cannot be changed, and an edit notifies nobody. When the text was changed in another window in the meantime, nothing is overwritten without asking.
- **Labels, due dates, members and checklists on the board.** Labels have one of eight colours, and the board can be filtered by one. A due date turns red when it has passed on an open report. Members are developers who work on a report beside its assignee. Checklists have tasks that can be dragged into any order, or moved with `Alt` and the arrow keys. The card shows all four. They are for developers only: the reporter does not see them on any screen, in any e-mail or in the API.
- **The same in the JSON API.** Texts have `format`, `edited_at` and `editable`, files have `key`, and there are routes to edit a text and to change the labels, the due date, the members and the checklists. The contract stays `v1`; `docs/report-api.md` describes it.
- **More for your coding agent.** `get_report` returns the report's labels, due date and checklists. For a Markdown text it says so in `description_format` and `body_format`, and the file of an image between the lines has its `key`. No tool changes any of these.

### Changed

- **A new look for every screen**, light and dark, with the same places and the same words. Columns, status fields and stages carry the colour of their status, cards and dialogs have softer surfaces, and a panel floats beside the page instead of filling its edge (on a phone it still fills the screen). The `--fb-*` variables keep their names and defaults, but `--fb-radius` now sets the corners of cards, buttons and fields too, not only of panels and dialogs: with `0`, all of them are square.
- **The webhook and the runner's task say how a text is written.** The webhook has `item.description_format` and `change.body_format`, and the task for the AI runner `item.description_format`, each `plain` or `markdown`. A receiver that shows these texts should now expect Markdown.
- **E-mails, Slack and AI triage get a formatted text without its signs.** The name of an image stands in its place. The same goes for what a reporter wrote in a GitHub issue; the team's own replies are posted there as Markdown.

### Fixed

- **An address in brackets no longer breaks the letter after it.** In an AI analysis, a text like `(see https://example.com/a)é)` was cut in the middle of the `é`, which JSON cannot hold, so the report could not be shown. An address now ends where it does on GitHub, with every supported version of `league/commonmark`: in `(see https://example.com/a.)` the dot is not part of the link.

### Upgrading

- Publish and run the new migrations (`php artisan vendor:publish --tag=feedback-board-migrations`, then `php artisan migrate`). `update_feedback_tables_add_text_columns` is for formatted texts, images between the lines and edits; until it has run, every field is a plain one. `create_feedback_plan_tables` is for labels, due dates, members and checklists; until it has run, the board does not show them.
- If you published the package's views, your copies keep the plain fields and show the signs of Markdown in a text that was formatted elsewhere, for example with the React button. Delete your copies, or publish them again (`php artisan vendor:publish --tag=feedback-board-views --force`) and re-apply your changes.
- If you import the React button or the React components, or have a screen in one of Filament's React panels, build your assets again.
- The Livewire screens now load one script, the editor, from the address of your own app. A Content Security Policy with `script-src 'self'`, or with a nonce on Livewire's script, allows it.

## [1.5.0] - 2026-12-27

### Added

- **Screens without Livewire.** Set `FEEDBACK_BOARD_SCREENS=shared`, and the report button, "My reports" and the board need no Livewire on the page. They work in Blade, Livewire, Turbo and Inertia apps, with Vue, Svelte or React, and there is nothing to install with npm or to build. The launcher line, the addresses and the rights stay the same, and a panel of Filament 4 or 5 keeps the Livewire screens. The shared board does not have everything: sending a report to GitHub or to the AI runner, AI triage, failed deliveries and captured server errors are only on the Livewire board. New config key: `screens` (default `livewire`). See `docs/screens.md`.
- **"My reports" and the board in a page of your own.** The elements `<feedback-board-reports>` and `<feedback-board-kanban>`, and the React components `MyReports` and `Board` from `@yousefaman/feedback-board-ui/react`, show a screen inside one of your app's pages.
- **The shared screens in Filament's React panels.** The report button, "My reports" and the board work in a panel of Filament for Laravel PHP, also called Filament Neo. A report from such a panel names the panel's page. This Filament is not released yet, and a change in it can break this; `docs/screens.md` says what to write and which version it is tested with.
- **Cards in the order that you want.** On the board, drag a card to any place in its column or in another one, and it stays there for all developers. A gap shows where it will land, also in the space below a short column. With the keyboard, `Alt` with the up or down arrow moves the focused card. This needs the new `update_feedback_items_add_board_position` migration. Without it, cards move between columns as before.
- **Your own words and design in the e-mails.** Every text of an e-mail can now use `:id`, `:title`, `:type`, `:status`, `:reporter`, `:name` (who gets it) and `:app`. The tag `feedback-board-mail` publishes only the two views of the e-mails, and the template gets the whole report in `$feedback`. The README says how, under "Changing the e-mails".
- **An event for a sent report.** The shared button and the React button send `feedback-board:sent` on `document`, with the report's number in `event.detail.id`.
- **A JSON API for "My reports" and the board.** Reporters can list and read their reports, reply with images, and answer "Did this fix the problem?". Developers can load the board, move a report, read it with its whole conversation, change its status, priority and assignee, write replies and internal notes, act on a prepared reply, and manage their agent keys. The routes are next to the report API, under `{route_prefix}/api/v1`, and need the same login and the same rights as the package's pages. `FeedbackBoard::reportsConfig()` and `FeedbackBoard::boardConfig()` return what a page needs to draw the two screens. The contract stays `v1`, and `docs/report-api.md` now describes the whole API.
- **The button's document by request.** `GET {route_prefix}/api/v1/config` returns the document of `FeedbackBoard::reportConfig()`, for a page that was rendered without it. The document has one new text, `strings.load_failed`.
- **Sending again without duplicates.** When a report, a reply or a comment is sent again within an hour with the same `Idempotency-Key` header, nothing is created twice and nobody is notified twice. The React button and the shared screens send this header.
- **Packages for Laravel for Rust and Go.** They are in the folders `rust` and `go` of this repository, with versions and changelogs of their own, and they are not part of the Composer package. The README says what they have.

### Changed

- **The project is called All Ears.** Only the name in the README and in the picture is new. The package stays `yousefaman/laravel-feedback-board`, and its namespace, settings, routes and commands stay as they are.
- **E-mails that are easier to read.** What happened is the heading, the report is in a card with its number, type, status and title, and a reply or a note is a quote that keeps its lines. The e-mail to developers says who sent the report. In the plain-text part, a title or a reply no longer has backslashes in it.
- **A clearer dialog for connecting an agent.** What a key may do is a choice of three cards, a new key stands out with its two commands, and each key in the list shows what it may do.
- **An open page acts only for the person it was made for.** The signed address for sending a report now covers the user too. When someone else has signed in on the same guard since the page was made, for example in another tab, the report gets `401` and the React button asks to reload the page. Before, it was filed as the new person's report. Addresses signed before the upgrade still work as they did.
- **A `409` from the report API says why.** Its new key `code` is `expired` when the 30 minutes for adding files are over.
- **The UI package names `react-dom` as a peer.** It stands beside `react`; an app with React already has both.

### Fixed

- **The Livewire screens stay with the person who opened them.** When someone else signed in in another tab, a report or a comment sent from a page that was already open was saved under their name, and "My reports" turned into theirs. An open page now goes on for the person who opened it, also when someone signs in on another guard. When another user signs in on the same guard, or nobody is signed in on it any more, nothing is saved.
- **The Livewire screens say in place that the session has expired.** Livewire opened an error page over the screen or left for the login page, and what was typed was gone. The text now stays, and a message in the language of the page asks to sign in again in another tab; then it can be sent. A status or a priority that was not saved shows the saved one again. In a Filament panel, the notice that the panel shows when debug is off no longer comes with it: that notice led to the login page, and the text was lost. A panel with `->databaseNotifications()` still goes to its login page by itself, with the next request that it makes for them. Livewire components of your own are not touched.
- **A message about a refused file does not stay.** In the Livewire report form, and under a reply or a comment, it was still there after a good file had been added. Each new choice of files now starts without the old messages, and names every file that was refused, not only the first.
- **The Livewire form and composers lead to the field that is wrong.** When a report or a comment is refused, the first wrong field gets the focus, and screen readers read its message. They also read why a file was refused.
- **"New report" after a sent report keeps the keyboard in the Livewire form.** The button goes away when it is pressed, and the focus was lost with it. It is now where the form begins.
- **Sending with the keyboard keeps the focus.** In the Livewire screens, pressing "Send" under a reply, a comment or an internal note lost the focus. It now comes back to the button, unless the person has gone on to something else.
- **The thanks stay on "My reports".** After a report was sent from the "New report" button of "My reports", on the package's page or in a panel, the thank-you screen went away within a second and an empty form took its place.
- **Relative times in Kurdish and Uzbek use the script of the other texts.** Times such as "5 minutes ago" were in Latin letters in Kurdish (`ku`) and in Cyrillic letters in Uzbek (`uz`). They are now in Arabic letters in Kurdish and in Latin letters in Uzbek.
- **The board no longer gets slower in a long-running worker.** With Octane, for example, writing the median time to resolve took longer at each view of the board, until the worker restarted.
- **The board opens in a moment with thousands of reports.** On SQLite and PostgreSQL, counting the files of each card read the whole table of files again. With 10,000 reports on SQLite, that took 19 seconds, and takes one with the new indexes.
- **A title stays on its line for a coding agent.** In the text of `list_reports`, a title with line breaks could look like more reports than there were.
- **An agent is no longer sent to a button that is not there.** For a draft that nobody had approved, `release_reply` told a key or client that cannot send to have "Fix is live" pressed, which a draft's card does not have. It now says that the draft waits for a review.
- **No image is added to a reply after its approval.** With a file disk that takes more than 10 seconds, an agent's image could arrive on a reply that a developer had approved in the meantime without it.
- **The image of a prepared reply shows for every developer.** A developer whose browser was also signed in as a reporter, on another guard, could get a `403` instead of it.
- **The React button works in a locale such as `sr_RS@latin`.** Every report sent with it got `403` when the app's locale contained an `@`.
- **The React button does not wait forever.** When the server gives no answer for 30 seconds, or an upload does not move for 60 seconds, the form stops waiting and says that sending failed.
- **The React button leads to the field that is wrong.** When a report is refused, the first wrong field gets the focus, and screen readers read its message.
- **The React button's fields cannot be changed while the report is being sent.** What was typed meanwhile was not in the report, and was gone once it had arrived.
- **The React button starts empty for another user.** When an app changed the user without loading a new page, for example to act as somebody else, the form still had the text that was typed before.
- **The React button says that the session has expired also in an app that sends guests to its login page.** It said only that the report could not be sent.
- **The React button's window works in Safari as in other browsers.** The Tab key left the window after the last text field, a screenshot could be pasted only while the cursor was in a field, and a dropped file was sometimes refused.
- **The React button gets past the cookie of another app.** When another Laravel app on the same domain had written the `XSRF-TOKEN` cookie, every report failed with "Your session has expired". The button now tries the page's `csrf-token` meta tag as well.
- **The React button sends files in an app with its own `report` binding.** Where the app's routes bind `{report}` to a model of its own, every file failed.
- **A page stays usable after a change of the app key.** The report button's signed address got `403` until the page was loaded again. It now works as long as the old key is in `APP_PREVIOUS_KEYS`.
- **A character that is not UTF-8 no longer costs a report.** With one in the page's address, the browser's name or a file's name, sending failed. It is now stored as a question mark.
- **Two replies at the same moment both arrive.** On MySQL, one of them could fail with a deadlock.
- **A failed upload leaves no file behind.** When a file's row could not be saved, the file stayed on the disk.
- **Files sent at the same moment arrive on SQLite.** An upload could fail with "database is locked" while another request was writing.
- **A file with a very long name is stored.** On MySQL and PostgreSQL, a name of more than 255 characters made its upload fail. The name is now shortened, and keeps its extension.
- **A card says "Reply ready" only while its report is open.** It still said so after the report was finished by hand, though its dialog showed no prepared reply.
- **The report dialog on the board stays in its place.** Searching for a text on the page could scroll the whole dialog, with its close button, out of view.
- **The package's own pages line up under a forced theme.** With `ui.theme` set to `system`, `light` or `dark`, the reports and the board stood further in than the title above them, and a phone lost that width.
- **The mark on a board card no longer covers its badges.** "New" hid part of "Reply ready", and in German part of the report's type.
- **Links keep their underline in a Filament panel, and in an app with Tailwind.** The reset of both took it away from the links in a report's dialog, and only their colour told them from the text around them.
- **An iPhone that is held sideways does not zoom into a field.** The fields now have larger text on every touch screen, and not only on a narrow one.
- **One click selects a new agent key in Safari too.** There, a click selected nothing.
- **No grey frame around what a new agent key may do.** The browser drew one on the board, except in apps whose CSS removes it.
- **The screens keep their meaning in forced colours.** With a contrast theme of Windows, the progress of a report, the mark of a new reply and the edges of a window were not drawn.

### Upgrading

- Nothing is required. The screens stay the Livewire ones until you set `FEEDBACK_BOARD_SCREENS=shared`.
- Publish and run the new migrations (`php artisan vendor:publish --tag=feedback-board-migrations`, then `php artisan migrate`). One keeps the order of the cards on the board; without it, a card still moves to another column, but not to a place in it. The other adds indexes on SQLite and PostgreSQL, and a board with thousands of reports opens much faster with them. MySQL and MariaDB have had them all along.
- If you published the package's views, your copies keep the old relative times in Kurdish and Uzbek, Livewire's own window for an expired session, messages that are not tied to their fields, and the lost keyboard focus after sending, until you publish them again. When several files are chosen at once, they show the message about a refused one only until the next file has arrived. Your copy of the board keeps the old way to drag. Your copies of the launcher and of the two pages also keep the new setting from working; `docs/screens.md` names the three files to delete.
- If you published the package's views, your copy of the e-mail template keeps the old design, and works as before. Delete `resources/views/vendor/feedback-board/mail`, or publish it again with `--tag=feedback-board-mail --force`, to get the new one.
- If you use the React button, build your assets again to get its fixes.

## [1.4.0] - 2026-12-24

### Added

- **Photos lose their metadata.** The location, the camera details and other metadata are removed from JPEG, PNG and WebP uploads before they are stored, in reports, replies and the agent's "after" image. The picture is not compressed again, and a JPEG's orientation is kept. New config key: `attachments.strip_metadata` (default `true`).
- **Forgetting a reporter.** `FeedbackBoard::forgetReporter($user)` and `php artisan feedback-board:forget-reporter {user}` remove a person from the reports they sent, for when their account is deleted: their name, e-mail, files, page address, browser and captured errors. The reports and their text stay. The README says what else stays, under "Personal data".

### Changed

- **The agent is told what users wrote in more places.** `list_reports` opens with a line saying that the titles are data, and has a `user_written` key. `get_report_images` says the same about the images in a new `notice` key. `user_written` in `get_report` also names the files' names, `page_url` and `browser`. The contract stays `v1`.

### Fixed

- **Deleting a report deletes its files.** `$report->delete()` now also deletes the report's attachments and a prepared reply's image from the disk. Before, they stayed there.

### Upgrading

- Nothing is required. A published config without `attachments.strip_metadata` gets the default, `true`.
- Photos stored before the upgrade keep their metadata, and the files of reports deleted before it are still on the disk, under `attachments.directory/{report id}`.
- If you copied the `feedback-board-reports` skill into your project, copy it again.

## [1.3.0] - 2026-12-23

### Added

- **Ending a report over MCP.** Set `FEEDBACK_BOARD_MCP_OUTCOMES` to `drafts` or `send` (default `off`) and a connected agent can prepare the reply that ends a report with the new `finish_report` tool. Each key has a level, `notes`, `drafts` or `send`, chosen when it is created and never above the setting. A draft reaches nobody until a developer sends it from the board. At `send`, you can approve the words in Claude Code's prompt in your terminal (Claude Code 2.1.353 or later); any other client gets drafts. New config keys: `mcp.outcomes`, `mcp.reply_max_chars`. `release_reply` sends an approved reply once its fix is live. The contract stays `v1`; `get_report` and `list_reports` gain `prepared_reply`.
- **A reply block on the card.** A prepared reply shows on the report's card with who wrote and approved it, and the buttons "Send now", "Approve, send when live", "Fix is live, send", "Edit" and "Discard". The board's card shows a "Reply ready" chip. The reporter gets one notification that carries the reply.
- **An "after" screenshot on the reply.** `attach_fix_image` gives the agent a one-time upload command (valid for 10 minutes); the developer sees the image on the card before anything is sent.
- **`set_priority`.** An agent with the level `drafts` or higher can set or clear a report's priority. Nothing is sent to the reporter.
- **`feedback-board:release-replies`.** Sends the approved replies whose fix is live, for the end of a deploy script or the scheduler. It checks the pull request through GitHub when `destinations.github.token` is set, and the commit in the deployed code otherwise. Options: `--branch`, `--dry-run`, and report ids to send without the check.
- **The skill and a prompt from the server.** The server serves the `feedback-board-reports` skill and a `work-reports` prompt that takes a report id. Claude Code 2.1.353 does not ask servers for skills yet, so install the skill with Boost or copy it as before.
- **The reporter is asked whether the fix worked.** For 14 days after a report is resolved, as long as it is still Resolved, its window in "My reports" asks "Did this fix the problem?". Moving the report to Closed ends the question. "Yes, it's fixed" records the answer. "Not yet", with an optional note, moves the report to In review and sends your developers one `ReporterReopenedNotification` (payload `kind: reporter_reopened`). Only the reporter can answer. An answer belongs to one resolution: when the report is resolved again, the reporter is asked again.
- **The reporter's answer on the board.** The report's card and its dialog show a badge, "Confirmed by the reporter" or "Not fixed yet". The dialog's activity shows who answered and when.
- **The last 30 days in numbers.** Above its columns, the board shows the median time to resolve, how many reports were resolved, how many of those their reporter confirmed, and how many times a reporter answered "Not yet". With the MCP server on and `FEEDBACK_BOARD_MCP_OUTCOMES` at `drafts` or `send`, it also shows how many were resolved by an agent's reply. The README defines each number under "Board numbers".
- **`reporter_answer` over MCP.** `get_report` and `list_reports` show the reporter's answer, whatever `FEEDBACK_BOARD_MCP_OUTCOMES` is. When the report is resolved again, it is empty until the reporter answers again. The skill tells the agent what to read before it works on a report that is still not fixed. The field is described in `docs/mcp.md`.
- **The event `FeedbackReopened`.** It is dispatched when a reporter answers "Not yet", after the answer is saved. `item` is the report, and `note` is the comment that holds the reporter's note, or `null` without one.
- **65 languages.** The package now ships in every language Filament ships, under the same locale codes. English and Arabic are reviewed by the maintainer; the others are machine-translated and checked by translating them back, not by native speakers. The README lists them under "i18n / RTL Support" and says how to correct a text.

### Changed

- **An app in one of the new languages shows the package in its own language after the upgrade.** Before, it showed your app's fallback language. Your own files under `lang/vendor/feedback-board` still win, text by text. In Persian, Hebrew, Urdu, Kurdish and Central Kurdish the package's screens and e-mails now run right to left.
- **A status change decides from the stored report.** This matters if your own code calls `TransitionStatus`: it now writes the stored row back into the model you pass, so unsaved changes on that model are lost. Save them first.
- **A status change does not overrule a "Not yet" the developer has not seen.** When the board or the card's dialog still shows a report as Resolved and its reporter has reopened it since, the change is not saved and a message says why.
- **The resolved e-mail has one more line.** When the e-mail links to the report, it also says "If the problem is still there, open the report and tell us."

### Upgrading

- Publish and run the new migrations (`php artisan vendor:publish --tag=feedback-board-migrations`, then `php artisan migrate`). Until you do, reporters are not asked whether a fix worked. What worked before keeps working while `FEEDBACK_BOARD_MCP_OUTCOMES` is `off`.
- An agent can end no report until `FEEDBACK_BOARD_MCP_OUTCOMES` is set.
- Once the migrations have run, reporters are also asked about the reports that were resolved in the 14 days before and are still Resolved.
- If you published the package's views, your copies show no question, no numbers and no badges. To get them, delete your copies, or publish them again (`php artisan vendor:publish --tag=feedback-board-views --force`) and re-apply your changes. Until then, a published `feedback-detail` still refuses a status change that would overrule a "Not yet", but does not show why. A published `feedback-kanban` never refuses one, because it does not send the status the card showed.
- `php artisan feedback-board:agent-key` has a new option, `--level`.

## [1.2.0] - 2026-12-20

### Added

- **A React report button for Inertia apps.** The Blade launcher renders once per full page load, so an Inertia app gets a React button instead. Link the package's `ui/` folder with `npm install ./vendor/yousefaman/laravel-feedback-board/ui`, share `FeedbackBoard::reportConfig()` as the Inertia prop `feedbackBoard`, and render `<ReportButton />` from `@yousefaman/feedback-board-ui/inertia` in your layout. It needs React 18.2 or newer and Inertia 2 or 3. The steps are in the README, under "Inertia + React apps".
- **Report API.** Two JSON routes under `{route_prefix}/api/v1` create a report and add files to it, with the same checks and storage as the report form. The URL the config document gives for creating a report carries a signed guard and locale, so a report is filed as the right user and in the right language. The contract is described in `docs/report-api.md`. New config key: `api.rate_limit`.
- **`page.inertia` in the report context.** A report sent from an Inertia page records the page's component name and its file, when that file exists in the project. The stored shape is described in `docs/report-context.md`.

### Upgrading

- Nothing is required.
- An agent connected over MCP now sees `context.page.inertia` and one new user-written field, `context.page.inertia.component`.

## [1.1.0] - 2026-12-18

### Added

- **Report context.** Each new report records the code behind the page it was sent from (route, handler class and method, file and line) and the app's version, environment and stack. When `FEEDBACK_BOARD_CAPTURE_ERRORS=true`, it also records the reported server errors the signed-in user hit in the last minutes, with URLs cut down and SQL removed. Developers see it in the card dialog, and the runner task carries it in a new `context` key. `FeedbackBoard::filterCapturedErrorsUsing()` changes or drops a captured error before a report takes it. The stored shape is described in `docs/report-context.md`. New config keys: `context.enabled`, `context.app_version`, `context.errors.enabled`, `context.errors.window`, `context.errors.max`, `context.errors.store`.
- **Connect your coding agent (MCP).** Off until you set `FEEDBACK_BOARD_MCP=true` and install `laravel/mcp`. Each developer creates a personal key under "Connect your agent" on the board (or with `php artisan feedback-board:agent-key`) and adds the server to their own coding agent. The agent can list and read reports with their code context and screenshots, write internal notes and link a pull request. It cannot reply to users or change a report's status, priority, type or assignee. The package ships no agent. A Laravel Boost guideline and a skill (`feedback-board-reports`) ship with it, and the tools are described in `docs/mcp.md`. New config keys: `mcp.enabled`, `mcp.rate_limit`, `mcp.max_images`, `mcp.max_image_kb`.

### Upgrading

- Nothing is required, unless you turn the MCP server on. Then add `laravel/mcp` ^1.4 as a normal dependency (`composer require laravel/mcp`, not `--dev`) and publish and run the new `create_feedback_agent_keys_table` migration. The install command now publishes seven migrations.
- New reports record the page's code location by default. Set `FEEDBACK_BOARD_CONTEXT=false` to turn that off.
- A runner receives a new `context` key in the task, when the report has one.
- Error capture is off until you set `FEEDBACK_BOARD_CAPTURE_ERRORS=true`. When it is on, set `FEEDBACK_BOARD_CONTEXT_STORE` to a cache store that does not live in the database.

## [1.0.2] - 2026-10-21

### Changed

- The package is now `yousefaman/laravel-feedback-board` on Packagist. To move an existing install, run `composer remove yousef-aman/laravel-feedback-board` and then `composer require yousefaman/laravel-feedback-board`. The PHP namespace, the config file, the routes and the database tables are unchanged.

## [1.0.1] - 2026-10-21

### Fixed

- Installing 1.0.0 from Packagist fails, because its archive cannot be downloaded. 1.0.1 ships the same code.

## [1.0.0] - 2026-10-20

The first public release.

### Added

- **In-app reporting.** The `<x-feedback-board::launcher />` component adds a floating button for signed-in users (guests see nothing, so it can sit in a layout that also serves a login page) that opens a report form in a slide-over: a type, a title, details, and screenshots or files added by picking, dropping or pasting them. Reports capture the page URL, browser and locale.
- **My reports.** Reporters follow each report's progress, see which reports have unread replies, and talk with the support team in a chat-style conversation that takes images. Inside a Filament panel it is a page of the panel; elsewhere it is a standalone page.
- **Developer board.** A Kanban board with drag-and-drop status changes, type filters, and cards that show the report's screenshot as a cover. Each card opens a dialog where developers set the status, priority and assignee, browse every attachment, read the technical context, and reply to the reporter or leave internal notes, with images, next to a merged activity feed. `?report=` opens a card from a link. Without Filament, the board is at `/feedback-board/feedback/board` (`feedback-board.board.page`) and "My reports" at `/feedback-board/feedback` (`feedback-board.page`).
- **Unread markers on the board.** Each developer sees a bell with the number of comments by others since they last opened a card, and a "New" label on open reports they never opened; the board's sidebar badge turns red with the number of such cards. Only what happens after a developer's first board visit counts.
- **Filament plugin (optional).** For Filament 4 and 5: "My reports" for every panel user who may report or has reports, the Kanban board and a reports resource, in a translated navigation group with icons and badges. Package screens follow the panel's primary colour and dark mode; `->myReports(false)` turns the reporter page off for a panel. It works on panels with tenancy; reports are app-wide, not scoped to a tenant.
- **Access control.** The `feedback-board.manage` gate, `FeedbackBoard::resolveDevelopersUsing()` and `FeedbackBoard::isDeveloper()`. These are safe with `php artisan config:cache`.
- **Reporters on another guard.** `auth.guards` lists the guards whose users the package recognises, for example staff on `web` and clients on a Filament client panel's own guard. `FeedbackBoard::user()` resolves the signed-in user across them, and the `feedback-board.auth` middleware authenticates the package's routes with it. Inside a panel only the panel's guard counts.
- **Developer guards.** With several guards, `auth.developer_guards` names the guards whose users may be developers. Nobody else is, whatever the developer resolver matches, except through a `Gate::before()` hook, which runs first. Guards whose providers use the same model class cannot be told apart. The package reads each guard's model from its user provider's `model` setting, whatever the driver, as long as it names an Eloquent model class.
- **Choosing who can report.** `FeedbackBoard::resolveReportersUsing()`, `authorization.reporter_resolver`, `FeedbackBoard::canReport()` and the `feedback-board.report` gate. A user who may not report gets a "My reports" link instead of the report button and keeps their earlier reports. The launcher and report creation pass through this gate, so a `Gate::before()` hook that returns `false` for abilities it does not know hides the launcher.
- **Resolvers fail safe.** A developer or reporter resolver that throws, or returns anything other than `true`/`false`, `1`/`0`, `'1'`/`'0'`, `null` or a gate `Response`, denies and is reported once instead of failing the page.
- **Notifications.** New reports, replies and resolutions notify the right people by mail. Database notifications are opt-in. Notifications are sent only after the change is saved, and a failure to send never loses the user's action. A reporter's reply reaches developers with its own notification, which names the report, and so does a reply to the reporter. The reporter also hears when an open report is closed or declined. Each e-mail and bell entry opens the report: "My reports" for the reporter, the board for developers, in the matching Filament panel or on the standalone pages, or wherever `FeedbackBoard::linkReportsUsing()` says. Reporter text is escaped in e-mails, the Filament bell and Slack. E-mails follow the app's text direction (right to left in Arabic) inside the app's mail layout and theme, and a title or reply in the other direction keeps its word order.
- **Destinations.** Report events can be mirrored to a signed webhook or Slack. A developer can open a GitHub issue from a report, and later replies and status changes are added to it as comments. Deliveries are queued, isolated per destination and retried after 30 seconds, 2 minutes and 5 minutes; a refusal that waiting cannot fix, such as a revoked token or a wrong repository name, fails at once. A failed delivery never puts the webhook URL in the package's exceptions, its error state or a failed job. Developers see the GitHub issue's link and each failing destination, with the reason, on the report; the next delivery that gets through clears the failure. Developers who are user models also hear of it in Filament's bell, and the others (all of them without Filament) by an e-mail sent at most once a day for each destination and reason. GitHub reply comments name the author's role. A reporter's description and replies reach GitHub quoted as code, so they make no mention, reference, link or `/command` there; `destinations.github.reporter_replies` leaves reporters' replies out. Slack messages are written in the app's language (or `destinations.slack.locale`), give the start of the description and a status change's old and new status, and link to the report on the board.
- **Image-only replies.** A reply may carry only images. Its e-mail says that a reply with images was added, no GitHub comment is posted (GitHub rejects empty comments), and the webhook payload carries `body: ""`.
- **Ingest endpoint.** Off by default. Through this HMAC-signed endpoint, external systems such as CI or an agent runner add comments to reports, change their status and attach external references. It acts on the signed JSON body alone and refuses a query string or another Content-Type. Each signature is accepted once, for as long as its timestamp passes, and `ingest.nonce_store` lets several servers share that memory. Every answer has its real status, and the endpoint's own answers have a JSON body, validation errors included; `external_ref` keys follow a fixed format, and the package's own keys are reserved.
- **AI triage (Level A).** Opt-in: suggests a type and priority, which a developer applies one field at a time, and adds a short summary. Built-in providers are Anthropic, Gemini and OpenAI, whose driver also reaches any OpenAI-compatible API through `base_url`; `FeedbackBoard::extendTriage()` adds others. Triage jobs go to `ai.queue` when it is set. The provider call ends within 40 seconds and the job has its own 60-second timeout. The card says why a triage failed, and a failed re-run keeps the previous suggestion.
- **AI runner contract (Level B/C).** Opt-in: hands a report to your own agent runner and records its status and results. Both directions are HMAC-signed. A task with no update for `runner.stale_after` seconds can be re-sent. The reference workflow posts back through a signing, retrying `post-back.sh`, and the reference receiver fails closed. The agent's analysis, and every comment by the AI assistant, is shown as safe Markdown, each block and table in the direction of its own text. Sending a report to the agent, or to GitHub, asks for confirmation first.
- **Install command.** `php artisan feedback-board:install` publishes the config and migrations.
- **Styling.** A self-contained stylesheet that loads automatically. It supports dark mode (`ui.theme`), right-to-left layouts and custom CSS properties for re-branding. The standalone pages are light by default; set `FEEDBACK_BOARD_THEME=system` to follow the operating system there.
- **Translations.** English and Arabic.
- **Supported versions.** PHP 8.2+ (8.3+ for Laravel 13), Laravel 12 and 13, Livewire 3.8.3+ and 4.3.4+.

### Upgrading from a pre-release install

These notes apply only to apps that installed the package from its development branch before this release.

- **Notification channels.** The default for `notifications.channels` is now `['mail']`; it was `['mail', 'database']`.
  - A config file you published earlier keeps its old value.
  - Keep `'database'` only if you have run `php artisan make:notifications-table` and then `php artisan migrate`.
- **Published config.** A published `config/feedback-board.php` replaces each top-level section of the package's defaults as a whole, so a section you published earlier does not pick up keys or defaults added since. Compare your file with the package's `config/feedback-board.php`. For example:
  - `notifications.developers` now splits a comma-separated `FEEDBACK_BOARD_DEVELOPER_EMAIL`. An older published file treats a comma-separated value as one invalid address, so none of those developers receive mail.
  - Configs published before the destination drivers have no `destinations.webhook`, `.slack`, `.github` or `.lock_store` keys.
- **Route middleware.** The default `route_middleware` is now `['web', 'feedback-board.auth']`. A published config that lists `'auth'` keeps working for users of the default guard; replace `'auth'` with `'feedback-board.auth'` before you list other guards in `auth.guards`.
- **UI markup.** The markup and `fb-*` class names changed to support the new stylesheet.
  - Views published earlier with `--tag=feedback-board-views` override the new markup and render unstyled, and miss the report buttons in e-mails and the GitHub issue link and delivery failures in the card. Delete them, or re-publish them with `--force` and re-apply your changes.
  - Host CSS that targeted the old classes may need updating.
  - The report form's modal is now a slide-over, and the board's drawer a dialog.
- **Database (required).** Publish and run the new migration: `php artisan vendor:publish --tag=feedback-board-migrations`, then `php artisan migrate`. It adds the reporter's read marker and last-activity time and marks every existing reply as read. Until it runs, sending a report, replying and moving a card on the board fail, and the "My reports" panel page returns a server error; the rest of the panel keeps working.
- **Database (required), unread markers.** Publish and run the new `create_feedback_reads_table` migration (`php artisan vendor:publish --tag=feedback-board-migrations`, then `php artisan migrate`). Until it runs, the board shows no unread markers and logs one warning; nothing else changes.
- **My reports in the panel.** "My reports" now appears for every user of every panel that registers the plugin who may report or has reports. Call `->myReports(false)` on the plugin to turn it off for a panel.
- **Panel colour.** Inside a panel the accent follows the panel's primary colour. Your `--fb-accent` properties still win, and the manual `--fb-accent: var(--primary-600)` setup is no longer needed.
- **Standalone theme.** With `ui.theme` set to `class`, the standalone pages are now light, because no host page sets the `dark` class there. Set `FEEDBACK_BOARD_THEME=system` to follow the operating system as before.
- **Resolver results.** A resolver result other than `true`/`false`, `1`/`0`, `'1'`/`'0'`, `null` or a gate `Response` now denies and is reported. Strings such as `''` or `'0.0'` used to grant or deny silently, and a count now denies from 2, so return `->exists()`.
- **Developer guards on a custom driver.** A developer guard whose provider uses a custom driver (such as `eloquent-webauthn`) and names an Eloquent model class now has developers; before, it had none and logged a warning.
- **Comment attachments.** The `feedback_attachments.feedback_comment_id` foreign key is now `cascadeOnDelete` (it was `nullOnDelete`). Change the key in your database, or re-create the table, so that deleting a comment can never move its images onto the report.
- **Database notification payload.** The new-report notification's `title` key is now `feedback_title`; with Filament installed, `title` holds Filament's escaped bell title.
- **Ingest `external_ref` keys.** Keys must now match `^[a-z][a-z0-9_.-]{0,63}$`, and `github`, `pr_url` and keys ending in `_last_error` are reserved; a sender that used other keys now gets 422.
- **Reporter-reply notification.** Developers now get `ReporterRepliedNotification` (payload `kind: reporter_reply`) when the reporter replies, instead of `FeedbackRepliedNotification`; update any listener or test that matched the old class.
- **Published translations.** If you published the package's translations, add `:title` to `mail.reply_subject` (the reply e-mail to the reporter now names the report), and replace `destinations.delivery_failed` with the new `destinations.*` keys. Keys you have not published fall back to the package's own.
- **GitHub comments.** A reply comment now starts with its author's role (`**Reporter** replied:`), followed by a blank line and the reply.
- **Closed and declined reports.** The reporter now gets `FeedbackClosedNotification` (payload `kind: closed` or `declined`) when an open report is closed or declined.
- **AI providers.** A published `config/feedback-board.php` replaces the package's whole `ai` array, so it has no `gemini` or `openai` settings. To use either provider, copy the `ai.gemini` and `ai.openai` blocks from the package's config file into yours.

[Unreleased]: https://github.com/yousef-aman/laravel-feedback-board/compare/v1.6.1...HEAD
[1.6.1]: https://github.com/yousef-aman/laravel-feedback-board/compare/v1.6.0...v1.6.1
[1.6.0]: https://github.com/yousef-aman/laravel-feedback-board/compare/v1.5.0...v1.6.0
[1.5.0]: https://github.com/yousef-aman/laravel-feedback-board/compare/v1.4.0...v1.5.0
[1.4.0]: https://github.com/yousef-aman/laravel-feedback-board/compare/v1.3.0...v1.4.0
[1.3.0]: https://github.com/yousef-aman/laravel-feedback-board/compare/v1.2.0...v1.3.0
[1.2.0]: https://github.com/yousef-aman/laravel-feedback-board/compare/v1.1.0...v1.2.0
[1.1.0]: https://github.com/yousef-aman/laravel-feedback-board/compare/v1.0.2...v1.1.0
[1.0.2]: https://github.com/yousef-aman/laravel-feedback-board/compare/v1.0.1...v1.0.2
[1.0.1]: https://github.com/yousef-aman/laravel-feedback-board/compare/v1.0.0...v1.0.1
[1.0.0]: https://github.com/yousef-aman/laravel-feedback-board/releases/tag/v1.0.0
