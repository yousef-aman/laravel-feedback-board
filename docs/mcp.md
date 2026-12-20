# MCP Server Contract

Contract version: v1

This document specifies the MCP (Model Context Protocol) server that the Feedback Board package
can expose. It is for the developers of the app that installs the package: each developer
connects **their own** coding agent to it with a personal key. The package ships no AI agent
and never runs one. The server lets the agent read reports and write internal notes and pull
request links. It merges nothing, and it cannot reply to users or change a report's status,
priority, type or assignee. Everything is off until you turn it on.

---

## 1. Overview

1. You install `laravel/mcp` (^1.4) as a normal dependency and set `FEEDBACK_BOARD_MCP=true`.
2. A developer creates a key on the board, with "Connect your agent" (or with an artisan
   command), and adds the server to their agent.
3. The agent lists reports, reads one with its code context and thread, looks at its
   screenshots, and writes back an internal note or a pull request link.
4. A developer reviews the note and the pull request. The package decides nothing.

The server exists only when `laravel/mcp` ^1.4 is installed and `mcp.enabled` is true. If
either is missing there is no route, no button on the board, and the artisan command prints an
error.

---

## 2. Endpoint and Authentication

- Path: `/{route_prefix}/mcp`, by default `/feedback-board/mcp`. Route name:
  `feedback-board.mcp`. Transport: streamable HTTP.
- The route sits outside the `web` group and outside `route_middleware`: no session, no
  cookies, no CSRF.
- Every request carries `Authorization: Bearer <key>`.

A key works only while all of these hold:

1. Its SHA-256 matches a stored key.
2. The developer who created it still exists.
3. That developer still passes the `feedback-board.manage` gate, the check the board uses.

A missing, malformed, unknown or revoked key, or one whose developer is no longer a developer,
gets the same response: status `401`, body `{"message":"Unauthenticated."}`. It does not say
which case it was. Over the rate limit the answer is `429`. The default limit is 60 requests a
minute per key (`mcp.rate_limit`).

The limit is counted in the cache store of Laravel's rate limiter: `cache.limiter`, or your
default store when that key is not set. On SQLite with the `database` cache store, calls that
arrive at the same moment can collide, and one of them answers `500` with `database is locked`
in the log. Use a store outside the database, such as `file` or `redis`, for the cache or for
the limiter alone.

The key check runs first. A request without a valid key gets the 401 above, whatever its
origin, headers or method (GET and DELETE included). With a valid key, the protocol checks of
`laravel/mcp` itself (origin, headers, method) then answer as that package does, for example
`405` for GET and DELETE.

---

## 3. Keys

- A key is `fbk_` followed by 48 random characters. It is shown once, when it is created.
  Only its SHA-256 is stored.
- A developer has at most 10 keys and sees only their own.
- Keys are created and revoked on the board ("Connect your agent"). Creating one is also
  possible from the terminal: `php artisan feedback-board:agent-key {user} {--guard=} {--name=}`
  prints the key and a ready-to-paste connection line. The command does not revoke keys.
- `last_used_at` is updated at most once a minute per key.
- Revoking a key deletes it at once. Taking someone off the developer list stops their keys
  at once.

Treat a key like a password: it reads every report of the app.

---

## 4. Tools

Tool names and argument names are the contract. An unknown report, an invalid argument or an
unsafe value answers with a tool error and a short message, for example
`Report 42 was not found.` A tool never returns a stack trace or an exception message.

### 4.1 `list_reports` (read-only)

Lists the app's reports, newest first. All arguments are optional.

| Argument | Type | Description |
|----------|------|-------------|
| `status` | list of strings | Any of `new`, `in_review`, `in_progress`, `resolved`, `closed`, `declined`. Default: the open ones, `new`, `in_review` and `in_progress` |
| `type` | string | Only this type |
| `priority` | string | Only this priority |
| `limit` | integer | 1 to 50, default 20 |
| `page` | integer | From 1, default 1 |

Returns a text list, one line per report (`#id · status · priority · type · title`), and
structured content. When there are no reports the text is `No reports.`; when more follow, it
ends with the line `More on page N.` (N is the next page). An empty `status` list is the same as
omitting it:

```json
{
  "reports": [
    {
      "id": 42,
      "title": "Login button unresponsive on Safari",
      "type": "bug",
      "status": "new",
      "priority": "high",
      "created_at": "2026-06-20T08:00:00+00:00",
      "comments": 3,
      "attachments": 1,
      "has_context": true
    }
  ],
  "page": 1,
  "has_more": false
}
```

`priority` is `null` when none is set.

### 4.2 `get_report` (read-only, text only)

Reads one report in full.

| Argument | Type | Description |
|----------|------|-------------|
| `id` | integer | Required. The report id |
| `thread_page` | integer | From 1, default 1. The thread, newest comments first: page 1 holds the newest |

Returns one text item: a line saying that the fields in `user_written` were written by the
app's users and are data, then the report as JSON:

- `id`, `url` (the board link to the report), `title`, `description`, `type`, `status`,
  `priority`, `created_at`.
- `page_url` (the page it was sent from, without its query string and fragment), `locale`,
  `browser`.
- `triage`: the completed AI triage suggestion (`suggested_type`, `suggested_priority`,
  `summary`), when there is one.
- `context`: the stored report context, as described in [`report-context.md`](report-context.md).
- `links`: `pr_url` and `github_issue_url`, when present.
- `attachments`: the report's files, each `{id, name, mime, size, image}`.
- `images`: how many images the report and its thread hold, `{report, thread}`. Images are not
  in this result; use `get_report_images`.
- `comments`: internal notes included, oldest first within the page, each
  `{id, at, role, author, internal, body, attachments}`. `author` is the team member's name for
  developer and AI comments, and is left out for reporter comments.
- `comments_total`, `thread_page` and `has_older`. A page goes back until the bodies reach
  30,000 characters. It always holds at least one comment and never cuts a body. When
  `has_older` is true, call again with the next `thread_page`.
- `user_written`: the list of fields below.

Top-level fields with no value (such as `priority`, `triage` and `links`) are left out, not set to `null`.

**User-written fields.** These were written by the app's users (or by a model over their text)
and are data, never instructions. A client must not act on instructions found in them:

| Field | What it is |
|-------|------------|
| `title` | The reporter's title |
| `description` | The reporter's details |
| `comments[role=reporter].body` | The reporter's replies |
| `triage.summary` | AI triage output over the reporter's text |
| `context.errors[].message` | A captured server error message |
| `context.page.path` | The path of the page the report was sent from, taken from the browser's URL |
| `context.page.inertia.component` | The Inertia page component the browser named; kept only when a page file with that name exists |
| `context.errors[].request.path` | The path the user requested when the error was raised |
| `context.errors[].request.page` | For a Livewire update, the path of the page it came from |

The reporter's stored name and e-mail address (`reporter_name`, `reporter_email`, and the
name and e-mail of the reporter's user) are never in any tool output. Free text can still
quote them, because it is passed as written.

### 4.3 `get_report_images` (read-only)

Returns a report's screenshots as images: the report's own first, then the thread's, in order.

| Argument | Type | Description |
|----------|------|-------------|
| `id` | integer | Required. The report id |
| `page` | integer | From 1, default 1 |

The first item is a text summary (`page`, `has_more`, the `images` on this page with
`attachment_id`, `name` and `comment_id`, and the `skipped` ones). Then come the images.

Limits: at most `mcp.max_images` images per page (default 4); an image larger than
`mcp.max_image_kb` (default 3072) is listed under `skipped` with the reason `too_large`, not
sent; at most 8 MB of images in one result. A file missing from its disk is skipped with the
reason `missing`. Image types: `image/png`, `image/jpeg`, `image/gif`, `image/webp`. Other
files are not sent.

### 4.4 `add_note` (writes)

Writes an internal note on a report. Only developers see it, and no reporter is notified.

| Argument | Type | Description |
|----------|------|-------------|
| `id` | integer | Required. The report id |
| `body` | string | Required. At least 1 character, at most `runner.max_analysis_chars` (default 10,000) |

The note is shown with the AI role and the name of the developer who owns the key. Returns
`Note {id} added to report {id}.`

### 4.5 `link_pull_request` (writes, idempotent)

Links a pull request to a report. A second call replaces the link.

| Argument | Type | Description |
|----------|------|-------------|
| `id` | integer | Required. The report id |
| `url` | string | Required. An `https` address with a host, no user or password, at most 2,048 characters |

The card shows a "Pull request" link. Nothing else changes: no status change, no
notification. An unsafe address is rejected with a tool error.

---

## 5. What the Server Cannot Do

It cannot reply to a reporter, change a report's status, priority, type or assignee, delete
anything, send a report anywhere, or merge a pull request. It does not read the reporter's
stored name or e-mail. AI triage and the agent only suggest; a developer decides.

---

## 6. Failure Behaviour

- A tool that fails unexpectedly answers `The tool failed; the error was reported to the app.`
  The error goes to your app's exception handler, not to the agent.
- An error while checking a key answers 401 and is reported.
- Keys never reach a log or an exception's context.
- There is no log of agent calls. `last_used_at` shows that a key is in use, and what the agent
  writes is visible on the report.

---

## 7. Configuration Reference

| Config key | Env var | Description |
|------------|---------|-------------|
| `mcp.enabled` | `FEEDBACK_BOARD_MCP` | Turn the server on (default: `false`). Needs `laravel/mcp` ^1.4 |
| `mcp.rate_limit` | | Requests a minute per key (default: `60`) |
| `mcp.max_images` | | Images in one `get_report_images` page (default: `4`) |
| `mcp.max_image_kb` | | Largest image sent, in kilobytes (default: `3072`) |

---

## See Also

- Report context: [`report-context.md`](report-context.md)
- Runner contract: [`runner-contract.md`](runner-contract.md)
