# Changelog

All notable changes to the Go module `github.com/yousef-aman/laravel-feedback-board/go` are documented in this file. The packages for PHP and Rust in the same repository have changelogs of their own.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.3.0] - 2026-12-29

**After this upgrade, run the two new migrations** with `laravel migrate`. Without them the screens of the package answer with an error.

### Added

- **Formatted texts.** The details of a report, the replies and the internal notes are written in an editor with bold, italic, headings, lists and links. Texts are stored as Markdown, and HTML in them is shown as text. Older texts stay as they were.
- **Images between the lines.** A picture that is pasted or dropped in a text lands where the cursor is. An image from another address is never loaded.
- **Edits.** Reporters can correct their own reports and replies, and developers their own replies and notes. An edited text says so, with the time. An edit notifies nobody, and a text in a closed or declined report stays as it is. When the text was changed in another window in the meantime, the editor says so and keeps what was typed.
- **Labels, due dates, members and checklists on the board**, for developers only. A reporter does not see them on any screen, in any mail or in the API. The board can be filtered by a label.
- **The same in the JSON API**, as in the package for PHP. Texts have `format`, `edited_at` and `editable`, files have `key`, and there are routes for the edits and for the four things on the board.
- **More for coding agents.** `get_report` returns the labels, the due date and the checklists. It says which texts are Markdown, and which file is an image between the lines. No tool changes any of these.

### Changed

- **A new look for every screen**, light and dark, with the same places and the same words. Columns and status fields carry the colour of their status, and a panel floats beside the page (on a phone it still fills the screen). The `--fb-*` variables keep their names and defaults, but `--fb-radius` now sets the corners of cards, buttons and fields too, not only of panels and dialogs.
- **A mail shows a formatted text without the signs of Markdown**, with the name of an image in its place. This is also true for `.Report.Description` in a view of your own.

## [0.2.0] - 2026-12-28

For `go.laravel.com` 0.7. An app that stays on 0.5 keeps version 0.1 of this package.

### Changed

- **`go.laravel.com` 0.7 is required.** `go get` updates it with the package, so read the [upgrade guide of the framework](https://github.com/laravel/go-framework/blob/v0.7.0/docs/upgrade.md). In this package nothing else changes: there are no new migrations or settings, and your code that uses it stays as it is.
- **`golang.org/x/text` 0.45** is required.

## [0.1.0] - 2026-12-27

The first release, for `go.laravel.com` 0.5.

### Added

- **The report button.** `{{ feedbackBoard }}` prints it in a layout, and `Button` shares it with an Inertia app. Its form takes files that are picked, dropped or pasted. Images lose their location and camera data before they are stored.
- **"My reports".** People read the answers to their reports, reply with images, and answer "Did this fix the problem?".
- **The board of the developers.** Six statuses, priorities, assignees, replies, internal notes, the history of each report, and the numbers of the last 30 days. Cards can be dragged to any place in a column.
- **Mail** to the developers about a new report, a reply and a problem that is still there, and to the reporter about the answer. It needs no queue worker. `FEEDBACK_BOARD_DEVELOPER_EMAIL` or `NotifyDevelopers` chooses the developers. An app can change the texts of a mail, with values such as `:title` and `:name` in them, and its design.
- **Forgetting a reporter.** `feedback-board:forget-reporter` and `ForgetReporter` remove a person from the reports they sent, and `DeleteReport` deletes a report with its files.
- **Coding agents.** With the package `mcp`, each developer can connect their own agent over MCP. It reads reports and their screenshots, writes notes and links pull requests. With `FEEDBACK_BOARD_MCP_OUTCOMES`, it also prepares the reply that ends a report. `feedback-board:agent-key` creates a key, and `feedback-board:release-replies` sends approved replies whose fix is live.
- **A skill** for agents, `feedback-board-reports`, that says how to work a report.
- **Screens in a page of the app.** `ReportsScreen` and `BoardScreen` return what such a page needs, with Inertia or without, also in a React panel of Filament.
- **The JSON API** behind the screens, the same as in the package for PHP.
- **Events** for a new report, a reply, a new status, and a problem that is still there.
- **65 languages**, right-to-left ones too, a dark mode, and texts and colours that an app can replace.
