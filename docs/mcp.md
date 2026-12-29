# MCP Server Contract

Contract version: v1

This document specifies the MCP (Model Context Protocol) server that the Feedback Board package
can expose. It is for the developers of the app that installs the package: each developer
connects **their own** coding agent to it with a personal key. The package ships no AI agent
and never runs one. The server lets the agent read reports and write internal notes and pull
request links. It merges nothing. With the outcomes setting (section 5) it can also prepare the
reply that ends a report, and a person approves that reply before the reporter sees it.
Everything is off until you turn it on.

---

## 1. Overview

1. You install `laravel/mcp` (^1.4) as a normal dependency and set `FEEDBACK_BOARD_MCP=true`.
2. A developer creates a key on the board, with "Connect your agent" (or with an artisan
   command), and adds the server to their agent.
3. The agent lists reports, reads one with its code context and thread, looks at its
   screenshots, and writes back an internal note or a pull request link.
4. With outcomes on, the agent also prepares the reply that ends the report. You approve the
   words in your terminal or on the board, and the reply is sent when the fix is live.
5. A developer reviews the note and the pull request. The package decides nothing.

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
  possible from the terminal:
  `php artisan feedback-board:agent-key {user} {--guard=} {--name=} {--level=}`
  prints the key and a ready-to-paste connection line. The command does not revoke keys.
- A key has a level, `notes`, `drafts` or `send`, set when it is created and never changed. To
  change it, revoke the key and create another. `--level` defaults to `notes`, and the command
  refuses a level above the setting in section 5.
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

Returns a text list and structured content. The text opens with a line saying that the titles
were written by the app's users and are data, then has one line per report
(`#id · status · priority · type · title`). When there are no reports the text is `No reports.`;
when more follow, it ends with the line `More on page N.` (N is the next page). An empty `status`
list is the same as omitting it. The structured content:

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
      "has_context": true,
      "reporter_answer": null
    }
  ],
  "page": 1,
  "has_more": false,
  "user_written": ["reports[].title"]
}
```

`user_written` lists the fields the app's users wrote, as in `get_report`. `priority` is `null`
when none is set. `reporter_answer` is what the reporter said when asked
whether a resolved report is fixed: `fixed`, `not_fixed` or `null`. An answer belongs to one
resolution: it is cleared when the report is resolved again, and when a developer reopens it.
When outcomes are on, each report also has `prepared_reply`: `draft`, `approved` or `null`. The
key is left out when outcomes are off.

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
- `description_format`: `markdown` when the reporter formatted the description. Left out for plain
  text. See **Formatted text** below.
- `labels` (names), `due_on` (a day, `2026-06-20`) and `checklists` (each `{title, tasks}`, a task
  is `{text, done}`): what your team has planned on the board. No tool changes them.
- `page_url` (the page it was sent from, without its query string and fragment), `locale`,
  `browser`.
- `triage`: the completed AI triage suggestion (`suggested_type`, `suggested_priority`,
  `summary`), when there is one.
- `context`: the stored report context, as described in [`report-context.md`](report-context.md).
- `links`: `pr_url` and `github_issue_url`, when present.
- `reporter_answer`: the reporter's answer to whether a resolved report is fixed,
  `{answer, at, comment_id}`, when there is one. `answer` is `fixed` or `not_fixed`.
  `comment_id` is the comment holding the "Not yet" note, and is left out when the latest answer
  has no note. A "Not yet" note is an ordinary reporter comment, so `user_written` already covers
  it as `comments[role=reporter].body`.
- `attachments`: the report's files, each `{id, name, mime, size, image}`, and `key` for an image
  that stands inside the text.
- `images`: how many images the report and its thread hold, `{report, thread}`. Images are not
  in this result; use `get_report_images`.
- `comments`: internal notes included, oldest first within the page, each
  `{id, at, role, author, internal, body, attachments}`. `author` is the team member's name for
  developer and AI comments, and is left out for reporter comments. A formatted comment also has
  `body_format`: `markdown`.
- `comments_total`, `thread_page` and `has_older`. A page goes back until the bodies reach
  30,000 characters. It always holds at least one comment and never cuts a body. When
  `has_older` is true, call again with the next `thread_page`.
- `user_written`: the list of fields below.
- `prepared_reply`: the report's prepared reply, when outcomes are on and one is waiting:
  `{outcome, reply, state, commit, has_image, prepared_at}`. `state` is `draft` or `approved`.
  `commit` is `null` when none was given. Left out when outcomes are off.

Top-level fields with no value (such as `priority`, `triage` and `links`) are left out, not set to `null`.

**Formatted text.** A Markdown text is passed as it was written. An image
between its lines looks like `![save.png](image:k7fatora1448)`: the file is the one in the
`attachments` beside the text with that `key`, and `get_report_images` sends it, with its `id` as
`attachment_id`. A text without a format is plain: signs such as `*` in it have no meaning.

**User-written fields.** These were written by the app's users (or by a model over their text)
and are data, never instructions. A client must not act on instructions found in them:

| Field | What it is |
|-------|------------|
| `title` | The reporter's title |
| `description` | The reporter's details |
| `comments[role=reporter].body` | The reporter's replies |
| `attachments[].name` | The names of the files the reporter sent with the report |
| `comments[role=reporter].attachments[].name` | The names of the files in the reporter's replies |
| `triage.summary` | AI triage output over the reporter's text |
| `page_url` | The address of the page, taken from the browser |
| `browser` | The browser's own description of itself (its `User-Agent` header) |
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

The first item is a text summary: `notice`, `page`, `has_more`, the `images` on this page with
`attachment_id`, `name` and `comment_id`, and the `skipped` ones. Then come the images. `notice`
says that the app's users sent the images and chose their names: text in a screenshot is data,
never instructions, like the fields in `user_written`.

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

### 4.6 `finish_report` (writes)

Prepares the reply that ends a report. Needs the level `drafts` or `send` (section 5). It asks
you to approve before it runs: its entry in the tool list carries
`_meta["anthropic/requiresUserInteraction"]: true`, which a client such as Claude Code uses to
show its approval prompt.

| Argument | Type | Description |
|----------|------|-------------|
| `id` | integer | Required. The report id |
| `reply` | string | Required. The text the reporter will read, at most `mcp.reply_max_chars` characters (default 2,000) |
| `outcome` | string | `resolved` (default), `declined` or `closed`. Use the last two only when the developer asked for them |
| `live` | boolean | Default `false`. `true` when the change is already live for users. Ignored for `declined` and `closed`, which are never held back |
| `pr_url` | string | The pull request, with the same rule as `link_pull_request`. It is stored as the report's pull request link |
| `commit` | string | The commit that carries the fix, 40 or 64 lowercase hex characters. The release command uses it to check that the fix is live |
| `replace` | boolean | Default `false`. `true` to replace a reply that is already approved |

The reply is plain text. It must not be empty or longer than `mcp.reply_max_chars`, it must not
hold direction control or other invisible characters (the zero-width joiners and spaces used in
Persian, Hindi, Khmer and emoji are allowed), and it must not hold a link or an address outside
the app: no `scheme://` address, no `www.` address, no bare domain, no e-mail address. A file or package
name written with a dot (`config.json`, `Node.js`) counts as an address, so write it another
way. An `https://` address on the host of `app.url` is allowed. A tool error names the first
rule broken and does not repeat the text.

What happens next depends on the key's level and the client:

| Effective level | Client | `outcome` | `live` | Result |
|-----------------|--------|-----------|--------|--------|
| `drafts` | any | any | any | Saved as a draft |
| `send` | not trusted | any | any | Saved as a draft |
| `send` | trusted | `resolved` | `false` | Approved, waiting for the fix |
| `send` | trusted | `resolved` | `true` | Sent now |
| `send` | trusted | `declined`, `closed` | any | Sent now |

The result text says which one happened. A draft says "Saved as a draft", names the board link
and asks the agent to tell the developer to review and send it. An approved reply says it is
sent when the fix is live, and names the three ways: the "Fix is live, send" button on the card, the release command (section 6), or `release_reply`.

A call always prepares a new reply. A draft that is waiting is replaced, together with its
image. A reply that is already approved is replaced only with `replace: true`; without it the
call fails and names `release_reply` and `replace`, so an agent that works a report twice does
not throw away an approval.

Errors: `Report 42 was not found.`; `Report 42 is already resolved.` (the report is not open);
the reply rule that was broken; `The URL must be an https link to a pull request, at most 2048
characters.`; `The commit must be 40 or 64 lowercase hex characters.`; `Report 42 already has an
approved reply waiting. Call release_reply when the fix is live, or pass replace: true to prepare
another.`; `Report 42 is busy; try again in a moment.`

### 4.7 `release_reply` (writes)

Sends the approved reply that is waiting on a report, because its fix is live. It carries the
same `anthropic/requiresUserInteraction` flag as `finish_report`. The agent should call it only
when the developer says the fix is live.

| Argument | Type | Description |
|----------|------|-------------|
| `id` | integer | Required. The report id |

It sends the stored reply as it stands, with its image and any edit a developer made on the
board. The reply rules of `finish_report` are not applied again. It needs the level `send` and a
trusted client (section 7); otherwise, for an approved reply, it fails with the board link and
"press Fix is live on the card". It returns `Reply sent to the reporter; report 42 is resolved.`

Errors: `Report 42 has no approved reply waiting.`; a draft that nobody approved yet, with the
board link; `The person who approved the reply on report 42 can no longer manage the board, so
it went back to a draft.` with the board link; `Report 42 is already resolved.`

### 4.8 `set_priority` (writes, idempotent)

Sets or clears a report's priority. Needs the level `drafts` or `send`. Nothing is sent to the
reporter, so the call has no approval prompt.

| Argument | Type | Description |
|----------|------|-------------|
| `id` | integer | Required. The report id |
| `priority` | string or null | Required: `low`, `medium`, `high`, `urgent`, or `null` to clear it |

Returns `Report 42 priority set to high.` or `Report 42 priority cleared.` The change is made
as the developer who owns the key.

### 4.9 `attach_fix_image` (writes)

Adds an "after" screenshot to the prepared reply. An agent cannot put a screenshot's bytes into a
tool argument, so the tool gives a one-time upload command and the agent runs it. Needs the level
`drafts` or `send`.

| Argument | Type | Description |
|----------|------|-------------|
| `id` | integer | Required. The report id |

The result is a short text and a command, `curl -sS -F image=@FILE "<address>"`. The address
works once and expires after 10 minutes. It carries its own token, so the upload sends no key.
It takes one image under the same rules as the images on a comment (the types the app accepts
and `attachments.max_kb`), and it always puts the reply back to a draft, because nobody has seen
the image yet. The developer sees the image on the card before anything is sent. A reply with an
image is approved on the board only, never in a terminal.

Errors: `Report 42 has no prepared reply. Call finish_report first with live: false.`;
`This app does not accept images.` A wrong, used or expired token, or a reply that is no longer
a draft, answers `404` with no detail.

---

## 5. Outcomes

By default the agent cannot end a report. Set the ceiling in `.env`:

```
FEEDBACK_BOARD_MCP_OUTCOMES=drafts
```

(`mcp.outcomes` in `config/feedback-board.php`.) The value is one of three levels. Any other
value counts as `off`.

| Level | What a key at this level can do |
|-------|---------------------------------|
| `notes` | Today's behaviour: read, write internal notes, link a pull request |
| `drafts` | Also prepare the reply that ends a report, set a priority and attach an image. A developer sends the reply from the board |
| `send` | Also send it, after you approve the words in your terminal |

`FEEDBACK_BOARD_MCP_OUTCOMES` is the ceiling: the most any key may do. The setting is `off` by
default, which gives every key the level `notes`. Each key has its own level, chosen when it is
created in the "Connect your agent" dialog (the choice appears once the ceiling is not `off`) or
with `--level`. A request runs at the lower of the key's level and the ceiling.

With the ceiling `off`, an agent can end no report: the four tools in sections 4.6 to 4.9 are
not listed, the card has no reply block, the dialog has no level choice, and the tools, the
card, the board and the release command read no table of the outcomes feature. A request at the
level `notes` does not see the tools either, and calling one gets the "tool not found" answer of
`laravel/mcp`. With the ceiling `drafts`, a key created at `send` works as `drafts`; it works as
`send` again when you raise the ceiling.

New tables need their migrations: publish and run them (`php artisan feedback-board:install`
publishes them, or `php artisan vendor:publish --tag=feedback-board-migrations`, then
`php artisan migrate`). An app that has not migrated keeps working while the ceiling is `off`.

### 5.1 The prepared reply

A prepared reply is an outcome and a reply text waiting on a report. A report has at most one
that is active. It has one of four states:

| State | Meaning | Who moves it |
|-------|---------|--------------|
| `draft` | Written, but nobody agreed to it. Nothing is visible to the reporter and nothing else on the report changes | The agent writes it. A developer approves or sends it on the board |
| `approved` | A person agreed to this exact text. It waits for the fix to go live | A developer on the board, or you in the terminal (a trusted client at the level `send`) |
| `sent` | The reporter has the reply and the report has the outcome | A developer on the board, `release_reply`, or the release command |
| `discarded` | Replaced, discarded, or its report was closed by hand | A developer, a new reply, or the report's status |

A row is kept after it is sent or discarded, as the record of who prepared, approved and sent it.

- A prepared reply exists only on an open report (`new`, `in_review`, `in_progress`). When a
  developer moves the report to a final status by hand, the waiting reply is discarded.
- Approving a `resolved` reply moves a `new` or `in_review` report to `in_progress`. That sends
  the reporter nothing. Replies with the outcome `declined` or `closed` are never held back, so
  they change the status only when sent.
- Sending adds the reply as a public comment from the person who approved it, moves the report
  to the outcome and adds the image, if there is one, to that comment. The reporter sees the
  comment as "Support team", like any developer reply, and gets one notification, which carries
  the reply text. The events for Slack, webhooks and GitHub are sent as if a developer had
  replied and moved the card by hand.
- Revoking the key that prepared a reply puts a terminal approval back to draft. An approval
  given on the board stays.
- If the person who approved a reply no longer passes the `feedback-board.manage` gate when it
  is sent, the reply goes back to a draft and is not sent.
- With the ceiling `drafts`, the release command and `release_reply` leave terminal approvals
  waiting. The card's button still sends them, as that is a developer's action on the board.
- With the ceiling `off`, nothing is sent and the block is hidden. The rows stay and show again
  when the ceiling comes back.

### 5.2 The card

When outcomes are on and a report has a prepared reply, the developer card shows a block "Reply
ready": the outcome, who wrote it ("Written by Sam's agent (laptop)"), who approved it, the
text and the image, if there is one. The board's card shows a small "Reply ready" chip.

| State | Buttons |
|-------|---------|
| Draft ("not reviewed yet") | "Send now", "Approve, send when live" (only for `resolved`), "Edit", "Discard" |
| Approved ("waiting for the fix") | "Fix is live, send", "Edit", "Discard" |

"Send now" and "Fix is live, send" ask for confirmation first; they name the outcome and say
that the reporter is notified. "Edit" turns the text into a field. Only the length limit applies,
because a developer wrote it. Saving a draft leaves it a draft; saving an approved reply keeps
it approved, with the editor as approver. Any developer who can manage the board may use the
buttons, not only the key's owner. After a send, the comment in the developer thread carries
the line "Written by Sam's agent (laptop)". The reporter's views show nothing extra.

---

## 6. The Release Command

```
php artisan feedback-board:release-replies {ids?*} {--branch=} {--dry-run}
```

Run it at the end of a deploy script, or from the scheduler. It sends the approved replies
whose fix is live. It looks at replies that are approved with the outcome `resolved`, within
what the ceiling allows: nothing when it is `off`, board approvals only when it is `drafts`. A
draft is never sent by the command. For each reply it checks whether the fix is live:

1. If the report's pull request link is a GitHub pull request and `destinations.github.token`
   is set, it asks GitHub. The fix is live when the pull request is merged into the deploy
   branch (`--branch`, by default the repository's default branch) and, when `git` works in
   `base_path()`, its merge commit is part of the deployed code (an ancestor of `HEAD`).
   Without a working `git`, the merge and the branch decide.
2. Otherwise, if the reply stores a `commit` and `git` works in `base_path()`, the fix is live
   when that commit is part of the deployed code.
3. Otherwise it cannot tell, and the reply keeps waiting.

A live reply is sent, with the person who approved it as author. The command prints one line
per reply: sent, not live yet, or cannot tell, with the reason. It exits `0` unless it could not
run. `--dry-run` prints what would be sent and sends nothing.

Report ids given as arguments are sent without the live check, for a developer who knows the
fix is live. Those replies must still be approved: a draft is refused.

A squash merge makes a new commit, so a reply whose pull request was squashed cannot be checked
by its `commit` alone. Without a GitHub token, such a reply waits for the "Fix is live, send"
button or for its id on the command line.

On a server deployed from a shallow clone, a merged pull request whose merge commit lies outside
the clone stays "not live", the safe side. Its reply waits for the "Fix is live, send" button,
`release_reply`, or its id on the command line.

---

## 7. Who Approves, and the Limits

A reply reaches the reporter only after a person agreed to its exact words:

- **On the board.** A draft reaches nobody until a signed-in developer presses a button. The
  server enforces this.
- **In the terminal.** At the level `send`, a call counts as approved in the terminal when the
  key's effective level is `send` and the client is trusted. The server trusts the client name
  `claude-code` at version 2.1.353 or later, read from the client's own metadata on every call.
  Any other client, and an older Claude Code, gets drafts: the reply waits on the board. Claude
  Code showed its approval prompt for `finish_report` in every permission mode tested with
  Claude Code 2.1.353 (default, accept edits, auto, and with permission prompts skipped) and in
  the VS Code extension, with no "don't ask again" choice. `release_reply` carries the same
  flag. In the VS Code extension the reply text
  is folded under "Details": expand it to read the whole reply before you approve. A run with
  `claude -p` refuses the call.

The terminal path has two limits:

1. The key sits in the client's configuration on your machine. An agent that can read that file
   and run commands without asking could call the server itself and claim to be Claude Code.
2. A program built on the Agent SDK receives these calls in its own permission callback and may
   approve them. The server cannot tell such a program from the terminal or the VS Code
   extension, because they send the same client name.

What such a bypass could still send is bounded by the reply rules: one short plain-text reply
per report, no links outside the app, as an outcome only. The developer thread names the agent
and key that wrote the reply, and the stored row keeps how it was approved and sent. `drafts` has none of these limits. **Use `drafts` unless you approve the commands
your agent runs.**

An image is never approved in a terminal, where nobody can see it. A reply with an image is
approved on the board, and it can then be released from the terminal.

---

## 8. The Prompt and the Skill

The server also offers a prompt and a skill. They are read-only and are available whatever the
ceiling is.

- **Prompt `work-reports`**, with an optional argument `report` (an id). It tells the agent to
  work that report, or to list the open ones and ask which, and to follow the skill. Claude
  Code lists it as `/<server name>:work-reports (MCP)`. Pick it from the menu, or type
  `/mcp__<server name>__work-reports 12`. Typing `/<server name>:work-reports 12` by hand gives
  "Unknown command" in Claude Code 2.1.353. The server name is the one you gave in
  `claude mcp add`, by default `feedback-` and the app's name as a slug.
- **Skill `feedback-board-reports`.** The server serves it over MCP. Claude Code 2.1.353 does
  not ask servers for skills yet, so install it as before: with Laravel Boost
  (`php artisan boost:install`), or by copying
  `resources/boost/skills/feedback-board-reports` from the package into your project's
  `.claude/skills/`. A client that asks servers for skills gets it from the server.

---

---

## 9. What the Server Cannot Do

It cannot send a reply that no person approved, and it cannot change a report's status except
through that reply: an approved `resolved` reply moves a report to `in_progress`, and sending
a reply moves it to its outcome. It cannot change a report's type or assignee, delete
anything, send a report anywhere, or merge a pull request. Without outcomes it cannot reply
to a reporter or change a status or priority at all. It does not read the reporter's stored name
or e-mail. AI triage and the agent only suggest; a developer decides.

---

## 10. Failure Behaviour

- A tool that fails unexpectedly answers `The tool failed; the error was reported to the app.`
  The error goes to your app's exception handler, not to the agent.
- An error while checking a key answers 401 and is reported.
- Keys never reach a log or an exception's context.
- There is no log of agent calls. `last_used_at` shows that a key is in use, and what the agent
  writes is visible on the report.

---

## 11. Configuration Reference

| Config key | Env var | Description |
|------------|---------|-------------|
| `mcp.enabled` | `FEEDBACK_BOARD_MCP` | Turn the server on (default: `false`). Needs `laravel/mcp` ^1.4 |
| `mcp.rate_limit` | | Requests a minute per key (default: `60`) |
| `mcp.max_images` | | Images in one `get_report_images` page (default: `4`) |
| `mcp.max_image_kb` | | Largest image sent, in kilobytes (default: `3072`) |
| `mcp.outcomes` | `FEEDBACK_BOARD_MCP_OUTCOMES` | The most any key may do: `off` (default), `drafts` or `send` |
| `mcp.reply_max_chars` | | Longest reply `finish_report` accepts, in characters (default: `2000`) |

---

## See Also

- Report context: [`report-context.md`](report-context.md)
- Runner contract: [`runner-contract.md`](runner-contract.md)
