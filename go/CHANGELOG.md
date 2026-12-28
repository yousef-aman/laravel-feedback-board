# Changelog

All notable changes to the Go module `github.com/yousef-aman/laravel-feedback-board/go` are documented in this file. The packages for PHP and Rust in the same repository have changelogs of their own.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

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
