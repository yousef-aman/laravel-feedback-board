# Changelog

All notable changes to the Go module `github.com/yousef-aman/laravel-feedback-board/go` are documented in this file. The packages for PHP and Rust in the same repository have changelogs of their own.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.1.0] - Unreleased

The first release, for `go.laravel.com` 0.5.

### Added

- **The report button.** `{{ feedbackBoard }}` prints it in a layout, and `Button` shares it with an Inertia app. Its form takes files that are picked, dropped or pasted. Images lose their location and camera data before they are stored.
- **"My reports".** People read the answers to their reports, reply with images, and answer "Did this fix the problem?".
- **The board of the developers.** Six statuses, priorities, assignees, replies, internal notes, the history of each report, and the numbers of the last 30 days.
- **Mail** to the developers about a new report, a reply and a problem that is still there, and to the reporter about the answer. It needs no queue worker. `FEEDBACK_BOARD_DEVELOPER_EMAIL` or `NotifyDevelopers` chooses the developers.
- **Forgetting a reporter.** `feedback-board:forget-reporter` and `ForgetReporter` remove a person from the reports they sent, and `DeleteReport` deletes a report with its files.
- **Coding agents.** A developer connects one with a key of their own, over MCP. It reads reports, writes notes, links pull requests, and prepares replies when the app allows it.
- **Screens in a page of the app.** `ReportsScreen` and `BoardScreen` return what such a page needs, with Inertia or without.
- **The JSON API** behind the screens, the same as in the package for PHP.
- **Events** for a new report, a reply, a new status, and a problem that is still there.
- **65 languages**, right-to-left ones too, a dark mode, and texts and colours that an app can replace.
