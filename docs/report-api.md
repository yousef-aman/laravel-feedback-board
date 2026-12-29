# Report API

Contract version: v1

The package has a JSON API. With it, a page can:

- send a report with its files,
- show reporters the reports they sent, and take their replies and corrections,
- show developers the board, and take their changes to a report.

The React report button and the [shared screens](screens.md) use it, and so can any other client that runs in the user's browser session. It does the same work as the package's own screens: the same checks, the same storage, the same notifications.

This page describes the API so you can call it from another front end. Its shape is versioned: the version is the `v1` in the path.

The packages for [Laravel for Rust and Go](../README.md#laravel-for-rust-and-go) have the same routes and documents. One status differs there: without a valid CSRF token they answer `403` with the header `X-CSRF-Error`, not `419`.

## Who may call it

The API is not public. A request must come from a signed-in user, in the same session the package's pages use.

- **Session.** The routes use your `route_middleware`, so the session, the guards in `auth.guards` and CSRF protection are the same as for the package's pages. Send the session cookie and the CSRF token (for example the `X-XSRF-TOKEN` header). Without a valid token the answer is `419`. On Laravel 13, a same-origin request from the browser passes the CSRF check by its origin, even without a valid token. So when the session has ended, expect `401` as well as `419`.
- **Guards.** A client that sends the signed query from the [config document](#the-config-document) is handled as the user of one guard. See [The pinned guard and locale](#the-pinned-guard-and-locale).
- **Ability.** To send a report, the user must pass the `create` ability on the report model (the `feedback-board.report` gate). The other routes for reporters give users only the reports they sent, and that includes developers. The board and the agent keys are for developers, who must pass the `feedback-board.manage` gate and the `viewAny` ability on the report model, as on the board's page. A user without the right gets `403`.
- **Errors are JSON.** Every error from these routes is JSON, even when the request sent no `Accept` header. A guest gets a JSON `401`, not a redirect to the login page.

## Routes

Every path below starts with `{prefix}/api/v1`, where `{prefix}` is your `route_prefix` (`feedback-board` by default). Every route name starts with `feedback-board.api.v1.`. `{report}` and `{feedbackReport}` stand for the id of a report, `{feedbackComment}` for the id of a comment, and `{label}`, `{checklist}` and `{task}` for the ids of those.

For reporters:

| Method and path | Name | What it does |
|---|---|---|
| `GET /config` | `config` | Gives the [config document](#the-config-document). |
| `POST /reports` | `reports.store` | Creates a report. |
| `POST /reports/{report}/attachments` | `reports.attachments.store` | Adds one file to a report. |
| `GET /reports` | `reports.index` | Lists the user's own reports. |
| `GET /reports/{feedbackReport}` | `reports.show` | Gives one of them, with its conversation. |
| `POST /reports/{feedbackReport}/replies` | `reports.replies.store` | Adds a reply. |
| `POST /reports/{feedbackReport}/answer` | `reports.answer.store` | Answers "Did this fix the problem?". |
| `POST /reports/{feedbackReport}/edit` | `reports.edit` | Changes the title and the description of the user's own report. |
| `POST /comments/{feedbackComment}/edit` | `comments.edit` | Changes the text of the user's own comment. Developers use it too. |
| `POST /comments/{feedbackComment}/attachments` | `comments.attachments.store` | Adds one more image to the user's own comment. Developers use it too. |

For developers:

| Method and path | Name | What it does |
|---|---|---|
| `GET /board` | `board.show` | Gives every report as a card, and the board's numbers. |
| `POST /board/moves` | `board.moves.store` | Changes a report's status, and answers with the board. |
| `GET /board/reports/{feedbackReport}` | `board.reports.show` | Gives one report with everything developers see. |
| `POST /board/reports/{feedbackReport}/status` | `board.reports.status` | Changes the status, and answers with the report. |
| `POST /board/reports/{feedbackReport}/priority` | `board.reports.priority` | Sets or clears the priority. |
| `POST /board/reports/{feedbackReport}/assignee` | `board.reports.assignee` | Assigns the report to the user, or to nobody. |
| `POST /board/reports/{feedbackReport}/comments` | `board.reports.comments.store` | Adds a reply or an internal note. |
| `POST /board/reports/{feedbackReport}/prepared/send` | `board.reports.prepared.send` | Sends the reply an agent prepared. |
| `POST /board/reports/{feedbackReport}/prepared/approve` | `board.reports.prepared.approve` | Approves it, to be sent when the fix is live. |
| `POST /board/reports/{feedbackReport}/prepared/edit` | `board.reports.prepared.edit` | Changes its text. |
| `POST /board/reports/{feedbackReport}/prepared/discard` | `board.reports.prepared.discard` | Discards it. |
| `GET /board/team` | `board.team` | Lists the developers who can be put on a report. |
| `POST /board/labels` | `board.labels.store` | Creates a label. |
| `POST /board/labels/{label}` | `board.labels.update` | Changes its name and colour. |
| `POST /board/labels/{label}/delete` | `board.labels.delete` | Deletes it, from every report too. |
| `POST /board/reports/{feedbackReport}/due` | `board.reports.due` | Sets or clears the due date. |
| `POST /board/reports/{feedbackReport}/labels` | `board.reports.labels` | Puts a label on the report, or takes it off. |
| `POST /board/reports/{feedbackReport}/members` | `board.reports.members` | Puts a developer on the report, or takes them off. |
| `POST /board/reports/{feedbackReport}/checklists` | `board.reports.checklists.store` | Adds a checklist. |
| `POST /board/reports/{feedbackReport}/checklists/{checklist}` | `board.reports.checklists.update` | Changes its title. |
| `POST /board/reports/{feedbackReport}/checklists/{checklist}/delete` | `board.reports.checklists.delete` | Deletes it with its tasks. |
| `POST /board/reports/{feedbackReport}/checklists/{checklist}/tasks` | `board.reports.tasks.store` | Adds a task at the end of the list. |
| `POST /board/reports/{feedbackReport}/tasks/{task}` | `board.reports.tasks.update` | Changes its text, or marks it as done or not done. |
| `POST /board/reports/{feedbackReport}/tasks/{task}/move` | `board.reports.tasks.move` | Moves it in its list or to another one. |
| `POST /board/reports/{feedbackReport}/tasks/{task}/delete` | `board.reports.tasks.delete` | Deletes it. |
| `GET /agent-keys` | `agent-keys.index` | Lists the user's own agent keys. |
| `POST /agent-keys` | `agent-keys.store` | Creates an agent key. |
| `POST /agent-keys/{id}/revoke` | `agent-keys.revoke` | Revokes one. |

## Requests and answers

Send JSON, or `multipart/form-data` when a file goes with the request. In multipart, write `1` and `0` for true and false.

An answer has its document under `data`. The TypeScript types of the documents are in [`ui/core/contract.ts`](../ui/core/contract.ts), and this page names the type next to each example. The type of the config document, `ReportConfig`, is in [`ui/core/types.ts`](../ui/core/types.ts).

- **Nothing is left out.** In reports, comments and cards every key is always there. A missing value is `null`, and an empty list is `[]`.
- **Times** are ISO 8601 with offset. A due date is a day without a time: `2026-06-20`. Ids are numbers. Sizes are in bytes.
- **Values, not words.** `status`, `type`, `priority` and the like are fixed values. The words to show for them are in `strings`, in the [documents of the screens](#the-documents-of-the-screens).
- **Send UTF-8.** A text in another encoding gets `422`.
- **Text is as people wrote it.** Titles, descriptions, comments, names and file names can contain HTML characters, so escape them. Descriptions and comments are plain text or Markdown: see [Formatted text](#formatted-text). The rest is plain text.

The answers shown on this page are real ones, for made-up reports. Some are shortened. `USER`, `SIGNATURE`, `VERSION`, `HASH` and `KEY` stand for values that are different in every app.

## Formatted text

A description and the body of a comment have a `format` beside them:

- `plain`: show the text as it is, with its line breaks.
- `markdown`: headings, **bold**, *italic*, lists, links, quotes, code, tables, and images between the lines. HTML in it is text, not HTML. A comment whose `role` is `ai` is always `markdown`.

When you send a text, send its `format` too. Without it the text is `plain`, so a client from before this feature keeps working.

An image in the text is one of the files of that report or comment:

```markdown
1. Open **Orders**.
2. Press Save:

   ![save.png](image:k7fatora1448)
```

- What follows `image:` is a key that the client makes up: 8 to 32 lower case letters and digits, different for each image of the text. Send the text first, then the file with the same value in the field `key`.
- A file in a report or a comment has its `key`, or `null` when it was sent without one. To draw the text, look the key up in the `attachments` beside it and show that `url`. A key without a file is an image that has not arrived: show its name.
- An image from any other address is not loaded. The text shows its name.
- A key is kept for images only.

E-mails, Slack, and what the package writes to a GitHub issue in a reporter's name get the text without the signs of Markdown.

Formatted texts and [edits](#change-a-text) need the `update_feedback_tables_add_text_columns` migration. In an app that has not run it, a Markdown text is stored as plain text, without its signs, and nothing can be edited.

## The config document

`FeedbackBoard::reportConfig()` returns an array that describes what the signed-in user may do, or `null` for a user who may not report and has no reports. An Inertia app shares it as the prop `feedbackBoard`; another client can read it from any page you render for the reporter.

There are two variants. `access` tells them apart.

For `access: "form"` (the user may report), with one of the four types and three of the texts:

<!-- tests/contract/config-form.json -->
```json
{
  "v": 1,
  "access": "form",
  "theme": "class",
  "dir": "ltr",
  "urls": {
    "reports": "https://app.test/feedback-board/api/v1/reports?guard=client&locale=en&user=USER&signature=SIGNATURE",
    "my_reports": "https://app.test/feedback-board/feedback",
    "stylesheet": "https://app.test/feedback-board/assets/stylesheet?id=VERSION"
  },
  "attachments": {
    "max_files": 5,
    "max_kb": 1024,
    "extensions": ["jpg", "jpeg", "png", "gif", "webp", "pdf", "txt", "log"]
  },
  "types": [
    { "value": "bug", "label": "Bug", "hint": "Something doesn't work as it should", "icon": "exclamation-triangle" }
  ],
  "editor": {
    "url": "https://app.test/feedback-board/assets/editor?id=VERSION",
    "strings": { "label": "Formatting", "bold": "Bold" }
  },
  "strings": {
    "launcher": "Report an issue",
    "heading": "Report an issue",
    "load_failed": "This could not be loaded."
  }
}
```

For `access: "reports"` (the user may not report but has earlier reports), only `v`, `access`, `theme`, `dir`, `urls.my_reports`, `urls.stylesheet` and `strings.my_reports` are present.

| Key | Type | Meaning |
|---|---|---|
| `v` | integer | Contract version. Always `1` for now. |
| `access` | string | `form` or `reports`. |
| `theme` | string | The configured theme: `class`, `system`, `light` or `dark`. |
| `dir` | string | `ltr` or `rtl`, from the request's locale. |
| `urls.reports` | string | Where to send a new report. Absolute, with a signed query. Only for `form`. |
| `urls.my_reports` | string | The "My reports" page. Absolute. |
| `urls.stylesheet` | string | The package stylesheet. Absolute. |
| `attachments.max_files` | integer | How many files one report may have. Only for `form`. |
| `attachments.max_kb` | integer | The largest file, in KB. It is the smallest of `attachments.max_kb` in the config, PHP's `upload_max_filesize` and PHP's `post_max_size`. Only for `form`. |
| `attachments.extensions` | array of strings | The allowed file extensions, in lower case. Only for `form`. |
| `types` | array | The report types, in the order of the `FeedbackType` enum. Only for `form`. |
| `types[].value` | string | The value to send as `type`. |
| `types[].label` | string | The name to show, in the request's locale. |
| `types[].hint` | string | A short help text, in the request's locale. |
| `types[].icon` | string | An icon name. |
| `editor` | object or null | The editor for [formatted texts](#formatted-text). `null` in an app that has not run the migration for them: every field is then a plain one. Only for `form`. |
| `editor.url` | string | The script of the editor, an ES module that is loaded when a field needs it. Absolute. |
| `editor.strings` | object | The names of its buttons, already translated. |
| `strings` | object | The texts the button and form show, already translated. |
| `strings.load_failed` | string | The text for a form that could not be loaded. Only for `form`. |

Rules:

- Keys are snake_case.
- `v` is an integer. Adding a key does not change it. Removing or renaming a key, or changing what one means, does. Readers ignore keys they do not know.
- `strings` is display text, already translated for the request's locale from the package's language files, so your own translations apply. The set of keys in `strings` can grow in any release: show the ones you know, and do not depend on the others. A text that the browser completes keeps a placeholder such as `:name`, `:size`, `:current`, `:total`, `:percent` or `:names`. Replace each one in a single pass.
- The document holds nothing secret and never carries the reporter's name, e-mail or report context.
- All URLs are absolute and keep your app's path prefix when the app is served from a sub-directory.

`GET {prefix}/api/v1/config` gives the same document under `data`, for a page that was not rendered with it. `data` is `null` where `reportConfig()` returns `null`.

- Add `?lang=ar` to get the texts in the language of the page that asks. The signed query in `urls.reports` then carries that language too. A value that cannot be a locale is ignored.
- The request has no signed query, so the answer is for whoever is signed in now. In an app with more than one session guard, that may not be the user the page was made for: put the document in the page there.

## The documents of the screens

Two more methods return what a page needs to draw a whole screen:

- `FeedbackBoard::reportsConfig()` for "My reports" (`ReportsScreenConfig`). It is `null` for a user who may not report and has no reports.
- `FeedbackBoard::boardConfig()` for the developer board (`BoardScreenConfig`). It is `null` for a user who may not see the board.

No route gives these two. Put them in the page that shows the screen. This is the one for "My reports", shortened:

<!-- tests/contract/reports-screen.json -->
```json
{
  "v": 1,
  "theme": "class",
  "dir": "ltr",
  "locale": "en",
  "app": { "name": "Acme", "url": "https://app.test" },
  "api": {
    "url": "https://app.test/feedback-board/api/v1",
    "query": "guard=client&locale=en&user=USER&signature=SIGNATURE"
  },
  "urls": { "stylesheet": "https://app.test/feedback-board/assets/stylesheet?id=VERSION" },
  "images": { "max_files": 5, "max_kb": 1024, "extensions": ["jpg", "jpeg", "png", "gif", "webp"] },
  "editor": {
    "url": "https://app.test/feedback-board/assets/editor?id=VERSION",
    "strings": { "label": "Formatting", "bold": "Bold" }
  },
  "time": {
    "ago": { "minute": { "p": [":n minute ago", ":n minutes ago"], "i": "01" } },
    "span": { "hour": { "p": [":n hour", ":n hours"], "i": "01" } }
  },
  "strings": {
    "board": { "my_reports": "My reports" },
    "screens": { "load_failed": "This could not be loaded." }
  },
  "form": { "v": 1, "access": "form" }
}
```

The board's document has the same keys, with `agents` and `planning` in place of `form`:

<!-- tests/contract/board-screen.json -->
```json
{ "agents": { "levels": ["notes", "drafts", "send"] }, "planning": true }
```

| Key | Meaning |
|---|---|
| `v`, `theme`, `dir`, `urls.stylesheet` | As in the config document. |
| `locale` | The page's language as a browser knows it (a BCP 47 tag): `pt-BR`, not `pt_BR`. |
| `app` | The name and address of your app. |
| `api.url` | The address that every route above starts with. |
| `api.query` | The signed query. Add it to every request, unchanged: `{api.url}/reports?{api.query}`. |
| `images` | What a reply or a comment accepts: `max_files` images on one comment, each of at most `max_kb` KB, with one of the `extensions`. `null` when `attachments.allowed_mimes` allows no image. |
| `time` | The words for relative times in the page's language, or `null` when the package has none for it. |
| `strings` | The texts of the screen, nested as in the package's language file. Your own translations apply. Placeholders such as `:count` stay in the text. |
| `form` | The config document above, for the form on the same page. `null` for a user who may not send reports. |
| `agents` | `levels` are the levels a new [agent key](#agent-keys) can have. `null` where agents cannot connect, and for a developer who cannot have a key. |
| `planning` | True when the app stores [labels, due dates, members and checklists](#labels-due-dates-members-and-checklists). |

In `time`, `ago` is for a moment ("5 minutes ago") and `span` for a duration ("5 minutes"). Each has the units `year`, `month`, `week`, `day`, `hour`, `minute` and `second`. `p` holds the patterns. `:n` stands for the count; a pattern without it says the count in words. `i` says which pattern a count uses: the first digit is for 1, the second for 2 and so on, and the last digit is for every higher count. In the example, 1 uses the first pattern, and 2 or more the second.

## The pinned guard and locale

A package route does not know which page a request came from. So the page decides, and `urls.reports` and `api.query` carry the decision in the query:

| Query key | Value |
|---|---|
| `guard` | The guard the page's user was found on. |
| `locale` | The locale of the page. |
| `user` | A code for the page's user, made with your app key. It does not show the user's id. |
| `signature` | A signature of the three, made with your app key. |

What to do: send to the URLs you are given, unchanged. Do not build the query yourself, do not reorder it and do not drop a key.

What the server does:

- **A request with a valid pin** is handled as the user of that guard, and nobody else. If nobody is signed in on that guard, the answer is `401`. The app locale is set to `locale` for that request, so validation messages and notifications use it.
- **A page made for someone else** gets `401`. When another user has signed in on that guard since the page was made, for example in another tab, the page does not act for them. Load the page again to go on.
- **A guard that is not listed** gets `401`. When `auth.guards` is set and does not name the pinned guard, the package recognises nobody on it.
- **A request with a pin that does not verify** (a key is missing, or the guard, the locale or the user was changed) gets `403`. This applies when any one of the four keys is present.
- **A request with no pin** is handled like the package's standalone pages: the guards in `auth.guards` (or the default guard), and the route's own locale.

**Your own locale middleware wins.** The pinned locale is set before your `route_middleware` runs. A middleware in that list that sets the locale changes it again.

**How long a pin works.** It has no end date. After a change of your app key, it works as long as the old key is in `APP_PREVIOUS_KEYS`; without that it gets `403`.

**Addresses signed by 1.4 or earlier** have no `user` and still work. For them, whoever is signed in on the guard when the request arrives is the user, as before.

## Create a report

`POST {prefix}/api/v1/reports`, with a JSON body.

```json
{
  "type": "bug",
  "title": "Save does nothing on the orders page",
  "description": "I pressed Save twice.",
  "page": {
    "url": "https://app.test/settings/profile",
    "inertia": { "component": "settings/profile" }
  }
}
```

| Field | Rule |
|---|---|
| `type` | Required. One of the `types[].value` of the config document. |
| `title` | Required. A string of at most 255 characters. |
| `description` | Optional. A string of at most 16000 characters. |
| `format` | Optional. How the description is written: `plain` (the default) or `markdown`. See [Formatted text](#formatted-text). |
| `page.url` | Optional. The URL of the page. It is used when it is a string of 1 to 2048 characters; otherwise the `Referer` header is used. |
| `page.inertia.component` | Optional. The Inertia component name. See [`page.inertia` in the report context](report-context.md#inertia-pages). |

`page` is context, and context never costs a report. Anything under `page` that is missing, malformed or too long is ignored; it is never a validation error. Unknown fields are ignored too.

The route takes an `Idempotency-Key`, so that [sending a request again](#sending-a-request-again) does not create a second report.

Response `201`:

<!-- tests/contract/report-created.json -->
```json
{
  "data": {
    "id": 11,
    "url": "https://app.test/feedback-board/feedback?report=11",
    "attachments": {
      "url": "https://app.test/feedback-board/api/v1/reports/11/attachments?guard=client&locale=en&user=USER&signature=SIGNATURE",
      "max_files": 5,
      "open_until": "2026-06-15T12:30:00+00:00"
    }
  }
}
```

| Key | Meaning |
|---|---|
| `data.id` | The report's id. |
| `data.url` | The page where the reporter can open this report. |
| `data.attachments.url` | Where to send the files. It carries the same pin as the create URL, when the request had one. Send to it unchanged. |
| `data.attachments.max_files` | How many files the report may have. |
| `data.attachments.open_until` | When the window for adding files closes, ISO 8601 with offset. |

The response never carries the report context or the reporter's name or e-mail.

## Add a file

`POST {prefix}/api/v1/reports/{report}/attachments`, as `multipart/form-data` with the field `file`. Send one file per request. An image that stands in the description goes with its [`key`](#formatted-text).

- Only the reporter of the report may add a file. Anyone else gets `403`.
- Files can be added for 30 minutes after the report was created (`data.attachments.open_until`), or after its reporter last [changed it](#change-a-text). Later, the answer is `409` with the code `expired`.
- A report may have at most `max_files` files. One more gets `422`, with the message on `file`.
- The file is checked and stored by the same code as the report form, so its type and size rules are the ones in `attachments` of the config document. A file that fails them gets `422`.
- The report's first image becomes its cover, so send the file you want as the cover first. The order of the requests decides it.

Response `201`:

<!-- tests/contract/report-attachment.json -->
```json
{
  "data": {
    "id": 9,
    "name": "search.png",
    "url": "https://app.test/feedback-board/attachments/9",
    "image": true,
    "size": 70,
    "key": null,
    "created_at": "2026-06-15T12:00:00+00:00"
  }
}
```

`size` is what was stored, in bytes. A JPEG, PNG or WebP image is stored without its metadata (`attachments.strip_metadata` in the config), so it can be smaller than the file you sent. A damaged image that the package cannot read is stored as it was sent.

## My reports

These routes work with the reports the signed-in user has sent. A developer reads and answers other people's reports through [the board](#the-board).

### The list

`GET {prefix}/api/v1/reports` gives all of them (`ReportRow[]`), the latest activity first. There are no pages.

<!-- tests/contract/reports.json -->
```json
{
  "data": [
    {
      "id": 5,
      "type": "bug",
      "title": "Checkout adds the delivery fee twice",
      "status": "in_progress",
      "activity_at": "2026-06-15T11:00:00+00:00",
      "replies": 4,
      "unread": 1
    }
  ]
}
```

`replies` counts the whole conversation, the reporter's own replies too. `unread` counts the team's replies since the reporter last opened the report. The list marks nothing as read.

A user who has not sent a report yet gets `[]`. A user who may not report and has no reports gets `403`.

### One report

`GET {prefix}/api/v1/reports/{feedbackReport}` (`ReporterReport`):

<!-- tests/contract/report-confirmed.json -->
```json
{
  "data": {
    "id": 3,
    "type": "bug",
    "title": "Export stops at 1,000 rows",
    "description": "Last year had more orders than that.",
    "format": "plain",
    "edited_at": null,
    "editable": true,
    "status": "resolved",
    "created_at": "2026-05-30T09:30:00+00:00",
    "page_url": "https://app.test/orders",
    "closed_at": null,
    "attachments": [],
    "comments": [
      {
        "id": 2,
        "role": "developer",
        "mine": false,
        "body": "The file has every row now.",
        "format": "plain",
        "edited_at": null,
        "editable": false,
        "created_at": "2026-06-01T09:25:00+00:00",
        "attachments": []
      }
    ],
    "asked_at": null,
    "confirmed": true,
    "read_before": "2026-06-02T07:15:00+00:00"
  }
}
```

| Key | Meaning |
|---|---|
| `format` | How the description, or the `body` of a comment, is written. See [Formatted text](#formatted-text). |
| `edited_at` | When its author last changed it, or `null`. Show that it was edited. |
| `editable` | True when the reader may [change it](#change-a-text). |
| `closed_at` | When a closed or declined report got that status. `null` for every other status. |
| `attachments` | The report's own files. The files of a comment are on the comment. |
| `comments` | The conversation, oldest first. `mine` is true for the reader's own replies. |
| `asked_at` | Set while the reporter is asked ["Did this fix the problem?"](../README.md#did-this-fix-it). Send it back with the [answer](#answer-the-question). |
| `confirmed` | True when the reporter has answered that the problem is fixed. |
| `read_before` | When the reporter had last read the report before this request, or when they sent it if they had not opened it since. The team's comments after it are new. |

- Only the report's reporter gets it. Anyone else gets `403`.
- Reading it marks it as read. So does every answer below that holds the report.
- It has only what a reporter may see. Internal notes, the priority, the assignee, the report context and the developers' names are never in it.

A file (`Attachment`) looks the same everywhere on this page:

<!-- tests/contract/comment-attachment.json -->
```json
{
  "data": {
    "id": 9,
    "name": "menu.png",
    "url": "https://app.test/feedback-board/attachments/9",
    "image": true,
    "size": 70,
    "key": "menu20260615",
    "created_at": "2026-06-15T12:00:00+00:00"
  }
}
```

`url` opens for a signed-in user who may see the file. When `image` is true it shows an image, and you can use it in an `<img>`. Any other file is downloaded.

### Reply

`POST {prefix}/api/v1/reports/{feedbackReport}/replies`, with a JSON body, or as `multipart/form-data` with an image.

| Field | Rule |
|---|---|
| `body` | A string of at most 16000 characters. Required when there is no `file`. |
| `format` | Optional. `plain` (the default) or `markdown`. See [Formatted text](#formatted-text). |
| `file` | Optional. One image, within the limits in `images` of the [screen's document](#the-documents-of-the-screens). |
| `key` | Optional. The key of that image in the text. |

The reply and its image are stored together, or not at all. Your developers are notified as for a reply in "My reports". The route takes an [`Idempotency-Key`](#sending-a-request-again).

The answer is `201`, with the new comment's id and the whole report (shortened here):

<!-- tests/contract/report-reply.json -->
```json
{
  "data": {
    "comment_id": 16,
    "report": {
      "id": 10,
      "status": "new",
      "comments": [
        { "id": 16, "role": "reporter", "mine": true, "body": "I found it: under \"Addresses\"." }
      ]
    }
  }
}
```

### Answer the question

`POST {prefix}/api/v1/reports/{feedbackReport}/answer`, while `asked_at` is set.

```json
{
  "fixed": false,
  "asked_at": "2026-06-13T15:00:00+00:00",
  "note": "It works on my computer, not on my phone."
}
```

| Field | Rule |
|---|---|
| `fixed` | Required. True or false. |
| `asked_at` | Required. The `asked_at` of the report, unchanged. |
| `note` | Optional. What is still wrong, at most 16000 characters. It is used only when `fixed` is false. |

The answer is `200`, with the report. After `false`, the report is in review again, `note` is a reply of the reporter, and your developers are notified.

When the question is no longer open, nothing is stored and the answer is `409` with the code `late`. This happens when a developer has changed the status, when the reporter has answered in another tab, when the report has been resolved again since, or when the 14 days for an answer are over.

### Add an image to a comment

A reply takes one image. To add more, send each one to `POST {prefix}/api/v1/comments/{feedbackComment}/attachments`, as `multipart/form-data` with the field `file`, and `key` for an image that stands in the text. `{feedbackComment}` is the `comment_id` from the answer to the reply.

- Only the author of the comment may add an image. A developer can add one to their own reply or internal note.
- Images can be added for 30 minutes after the comment was written or last [changed](#change-a-text). Later, the answer is `409` with the code `expired`.
- A comment may have at most `images.max_files` images, the first one included. One more gets `422`, with the message on `file`.

The answer is `201`, with the file as shown above.

### Change a text

People can correct what they wrote: a reporter their report and replies, a developer their replies and internal notes. Nobody can change the words of someone else, and what an AI wrote cannot be changed. `editable` in a document says whether the reader can change that text.

`POST {prefix}/api/v1/reports/{feedbackReport}/edit`:

```json
{
  "title": "Hijri dates on invoices",
  "description": "We need the **Hijri** date too.",
  "format": "markdown",
  "edited_at": null
}
```

`POST {prefix}/api/v1/comments/{feedbackComment}/edit` has `body` in place of the title and the description.

| Field | Rule |
|---|---|
| `title` | Required for a report. A string of at most 255 characters. |
| `description` | Required for a report. A string of at most 16000 characters. `null` or an empty string removes the text. |
| `body` | Required for a comment. A string of at most 16000 characters. It can be empty only when the comment has a file that is not in its text. |
| `format` | Required. `plain` or `markdown`. |
| `edited_at` | Required. The `edited_at` of the text you show, unchanged; `null` when it has not been edited. |

The answer is `200`, with the text as it is now (`ReportText` or `CommentText`):

<!-- tests/contract/comment-edited.json -->
```json
{
  "data": {
    "id": 13,
    "body": "Still nothing. I looked in *spam* too.",
    "format": "markdown",
    "edited_at": "2026-06-15T12:00:00+00:00",
    "attachments": []
  }
}
```

- Nobody is notified, and the old text is not kept. The time of the change is in `edited_at`, which is later after every edit.
- A stored text can be longer than 16000 characters when it was not sent to this API. It can keep its length, but it cannot grow.
- The files of images that are no longer in the text are deleted. Files beside the text stay.
- New images go to the same routes as before, for another 30 minutes. Send the text first, then each image with its `key`.
- A text of a closed or declined report cannot be changed: `409` with the code `closed`.
- When the text was changed in another window since, nothing is stored and the answer is `409` with the code `changed`. `data` is the text as it is now.

## The board

These routes are for [developers](#who-may-call-it).

### All reports

`GET {prefix}/api/v1/board` gives every report as a card, and the board's numbers (`BoardDocument`). There are no pages. The newest report is first, except where a developer has [put a card somewhere else](#move-a-report). Keep this order in each column.

<!-- tests/contract/board.json -->
```json
{
  "data": {
    "reports": [
      {
        "id": 5,
        "type": "bug",
        "title": "Checkout adds the delivery fee twice",
        "status": "in_progress",
        "priority": "urgent",
        "created_at": "2026-06-08T09:12:00+00:00",
        "reporter": "Lena Hart",
        "assignee": "Dana Reed",
        "cover": {
          "id": 1,
          "name": "checkout.png",
          "url": "https://app.test/feedback-board/attachments/1",
          "image": true,
          "size": 48211,
          "created_at": "2026-06-08T09:12:00+00:00"
        },
        "replies": 4,
        "internal": 2,
        "attachments": 6,
        "news": { "new": false, "unread": 1 },
        "answer": null,
        "prepared": true,
        "labels": [1, 2],
        "due_on": "2026-06-14",
        "members": ["عمر الزهراني", "Dana Reed"],
        "tasks": { "done": 2, "total": 4 }
      }
    ],
    "labels": [
      { "id": 1, "name": "Billing", "color": "red" },
      { "id": 2, "name": "الفواتير والطباعة", "color": "blue" }
    ],
    "numbers": { "median": 127800, "resolved": 2, "by_agent": 1, "confirmed": 1, "not_yet": 1 }
  }
}
```

| Key | Meaning |
|---|---|
| `reporter` | The reporter's name, or their e-mail address when the name is not known. `null` without either. |
| `cover` | The first image among the report's own files. |
| `replies`, `internal`, `attachments` | How many public comments, internal notes and files the report has. The files of comments and notes count too. |
| `news` | What is new for this developer: `new` for a report they have not opened, and `unread` for the comments of others since they last opened it. Their first request only sets the start, so nothing is new then. `null` when the `create_feedback_reads_table` migration has not run. |
| `answer` | The reporter's answer to "Did this fix the problem?": `fixed`, `not_fixed` or `null`. |
| `prepared` | True when a [prepared reply](#the-prepared-reply) waits on the report. |
| `labels` | In a report, the ids of its labels. Beside `reports`, every label of the board, in the order they were created. |
| `due_on` | The day the work is due, or `null`. |
| `members` | The names of the developers on the report, besides the assignee. |
| `tasks` | How many tasks its checklists have together, and how many are done. `null` without a task. |
| `numbers` | The last 30 days, as the README defines them under ["Board numbers"](../README.md#filament-integration). `median` is in seconds. `by_agent` is `null` while agents may not end reports. |

### Move a report

`POST {prefix}/api/v1/board/moves`:

```json
{ "report": 10, "status": "in_review", "shown": "new" }
```

`status` is the new status. `shown` is the status the developer saw when they moved the card. These three fields are required.

To put the card at a place in its column, also send the reports next to it there:

```json
{ "report": 10, "status": "in_review", "shown": "new", "above": 8, "below": 5 }
```

`above` is the report right above the card, and `below` the one right below it. At the top or the bottom of a column, only one of them exists. The card goes right below `above`. When that report has left the column, it goes right above `below`. Without both fields, or when neither report is in the column any more, the card goes to its last place, or to its date when it never had one.

With the same value in `status` and `shown`, only the place changes, and nobody is notified. When another developer has moved the report to another status meanwhile, it stays there. The order is the same for all developers.

The answer is `200`, with the whole board. The reporter is notified as for a move on the package's board.

When two developers move the same report, the last move counts. `shown` is there for one case: when it is `resolved` and the reporter has reopened the report since, nothing is changed and the answer is `409` with the code `reopened`. So the developer reads first what is still wrong.

### One report for developers

`GET {prefix}/api/v1/board/reports/{feedbackReport}` (`DeveloperReport`). Shortened here to one or two entries of each list, and files to their id and name:

<!-- tests/contract/board-report-conversation.json -->
```json
{
  "data": {
    "id": 5,
    "type": "bug",
    "title": "Checkout adds the delivery fee twice",
    "description": "Two lines say delivery.\n\nI paid 40 instead of 20.",
    "format": "plain",
    "edited_at": null,
    "editable": false,
    "status": "in_progress",
    "priority": "urgent",
    "created_at": "2026-06-08T09:12:00+00:00",
    "reporter": "Lena Hart",
    "assignee": "Dana Reed",
    "answer": null,
    "cover": { "id": 1, "name": "checkout.png" },
    "attachments": [
      { "id": 1, "name": "checkout.png" },
      { "id": 2, "name": "receipt.pdf" }
    ],
    "context": [
      {
        "field": "page_url",
        "value": "https://app.test/checkout?step=3&coupon=JUNE",
        "href": "https://app.test/checkout?step=3&coupon=JUNE"
      },
      { "field": "code", "value": "app/Http/Controllers/CheckoutController.php:42", "href": null }
    ],
    "pull_request": "https://github.com/acme/shop/pull/128",
    "feed": [
      {
        "kind": "comment",
        "id": 14,
        "role": "developer",
        "name": "Dana Reed",
        "internal": false,
        "body": "We found it and are testing the fix.",
        "format": "plain",
        "edited_at": null,
        "editable": false,
        "created_at": "2026-06-14T17:00:00+00:00",
        "attachments": [],
        "written_by": null
      },
      {
        "kind": "activity",
        "id": 19,
        "action": "status_changed",
        "actor": "Dana Reed",
        "from": "in_review",
        "to": "in_progress",
        "assignee": null,
        "created_at": "2026-06-08T11:05:00+00:00"
      }
    ],
    "prepared": {
      "state": "approved",
      "outcome": "resolved",
      "body": "Delivery is counted once now. Please try again.",
      "image_url": "https://app.test/feedback-board/prepared-replies/3/image?v=9e2ebaed92f1",
      "written_by": { "name": "عمر الزهراني", "key": "laptop" },
      "approved_by": "Dana Reed",
      "fingerprint": "HASH"
    },
    "labels": [1, 2],
    "due_on": "2026-06-14",
    "members": [{ "key": "HASH", "name": "Dana Reed" }],
    "checklists": [
      {
        "id": 1,
        "title": "Fix",
        "tasks": [
          { "id": 2, "text": "Find where delivery is added", "done": true },
          { "id": 3, "text": "Test with <b>pick-up</b>", "done": false }
        ]
      }
    ]
  }
}
```

| Key | Meaning |
|---|---|
| `format`, `edited_at`, `editable` | As in [the reporter's document](#one-report). `editable` is true for the developer's own comments, and for the description when the developer sent the report. |
| `attachments` | Every file of the report, those of comments and internal notes too. |
| `context` | Rows of the [report context](report-context.md), as far as the report has them: `page_url`, `browser`, `locale`, `route`, `code`, `frontend_file` and `app_version`. `href` is set for a web address only. Captured server errors are not in it. |
| `feed` | Comments and activity in one list, newest first. `kind` tells them apart. |
| `feed[].internal` | True for an internal note. The reporter never sees it. |
| `feed[].name`, `feed[].actor` | Who it was, or `null` when that is not known. |
| `feed[].written_by` | Set when a developer sent a reply that an agent wrote: the developer whose agent it was, and the name of the key. |
| `feed[].assignee` | The person who was assigned, or put on the report or taken off it. |
| `prepared` | The [prepared reply](#the-prepared-reply) that waits on the report, or `null`. |
| `labels`, `due_on`, `members`, `checklists` | [The plan](#labels-due-dates-members-and-checklists). `labels` has ids: the names and colours are in the board's document. |

Reading it marks it as read for this developer. So does every answer below that holds the report.

### Change a report

| Route | Body |
|---|---|
| `POST {prefix}/api/v1/board/reports/{feedbackReport}/status` | `{ "status": "in_progress", "shown": "new" }`. The same fields and the same refusal as for [a move](#move-a-report). |
| `POST {prefix}/api/v1/board/reports/{feedbackReport}/priority` | `{ "priority": "high" }`, or `null` to clear it. |
| `POST {prefix}/api/v1/board/reports/{feedbackReport}/assignee` | `{ "assignee": "me" }`, or `null` for nobody. |

No field may be left out: `{}` does not clear a priority, it gets `422`. The answer is `200`, with the report.

### Labels, due dates, members and checklists

They are the developers' plan for a report. Reporters never see any of it, and nobody is notified.

| Route | Body |
|---|---|
| `POST {prefix}/api/v1/board/reports/{feedbackReport}/due` | `{ "due_on": "2026-06-30" }`, or `null` to clear it. The year is 2000 or later. |
| `POST {prefix}/api/v1/board/reports/{feedbackReport}/labels` | `{ "label": 1, "on": true }`, or `false` to take it off. |
| `POST {prefix}/api/v1/board/reports/{feedbackReport}/members` | `{ "member": "KEY", "on": true }`, or `false` to take them off. The key comes from the team, or from `members` of the report. |
| `POST {prefix}/api/v1/board/reports/{feedbackReport}/checklists` | `{ "title": "Fix" }`, at most 120 characters. |
| `POST {prefix}/api/v1/board/reports/{feedbackReport}/checklists/{checklist}` | The same. |
| `POST {prefix}/api/v1/board/reports/{feedbackReport}/checklists/{checklist}/tasks` | `{ "text": "Count it once" }`, at most 500 characters. |
| `POST {prefix}/api/v1/board/reports/{feedbackReport}/tasks/{task}` | `{ "done": true }`, `{ "text": "Count it twice" }`, or both. |
| `POST {prefix}/api/v1/board/reports/{feedbackReport}/tasks/{task}/move` | `{ "checklist": 2, "above": 4, "below": null }`. `checklist` is the list it goes to. `above` and `below` are the tasks next to it there, as for [a card](#move-a-report); without both, the task goes last. |

The two `delete` routes need no body. Every answer is the report: `201` for a new checklist or task, otherwise `200`.

The labels belong to the board, and every developer can change them. `POST {prefix}/api/v1/board/labels` creates one:

```json
{ "name": "Speed", "color": "green" }
```

`name` has at most 50 characters. `color` is `gray`, `red`, `orange`, `yellow`, `green`, `blue`, `purple` or `pink`. The answer is `201`, with the id of the new label and all of them:

<!-- tests/contract/board-label-created.json -->
```json
{
  "data": {
    "id": 4,
    "labels": [
      { "id": 1, "name": "Billing", "color": "red" },
      { "id": 4, "name": "Speed", "color": "green" }
    ]
  }
}
```

`POST {prefix}/api/v1/board/labels/{label}` takes the same body. That route and the one that deletes a label answer with the list of labels (`Label[]`).

`GET {prefix}/api/v1/board/team` lists the developers who can be put on a report (`Person[]`), in the order of their names:

<!-- tests/contract/board-team.json -->
```json
{ "data": [{ "key": "HASH", "name": "Dana Reed" }] }
```

The package does not search your users. The list has the developers it notifies, those who have opened the board, and the one who asks. A `key` only means something to these routes.

- When a label, checklist, task or person is no longer there, nothing is stored and the answer is `409` with the code `gone`. To delete or take off what is already gone is no error.
- The feed shows changes of the due date and of members, with the actions `due_changed`, `member_added` and `member_removed`. Labels and tasks are not in it.
- All of this needs the `create_feedback_plan_tables` migration. In an app that has not run it, these routes answer `404`, the lists are empty, and `planning` is false.

### Comment on a report

`POST {prefix}/api/v1/board/reports/{feedbackReport}/comments`, with a JSON body, or as `multipart/form-data` with an image.

| Field | Rule |
|---|---|
| `body` | A string of at most 16000 characters. Required when there is no `file`. |
| `format` | Optional. `plain` (the default) or `markdown`. See [Formatted text](#formatted-text). |
| `internal` | Required. True for an internal note. False for a reply, which the reporter reads and is notified about. |
| `file` | Optional. One image, within the limits in `images` of the screen's document. |
| `key` | Optional. The key of that image in the text. |

The answer is `201`, with `comment_id` and `report`. More images go to [the comment](#add-an-image-to-a-comment). The route takes an [`Idempotency-Key`](#sending-a-request-again).

### The prepared reply

An agent can prepare the reply that ends a report. It waits in `prepared` until a developer decides. [The prepared reply](mcp.md#51-the-prepared-reply) in the MCP contract explains its states.

| Route | What it does |
|---|---|
| `POST {prefix}/api/v1/board/reports/{feedbackReport}/prepared/send` | Sends it as a reply of this developer, and gives the report the status in `outcome`. |
| `POST {prefix}/api/v1/board/reports/{feedbackReport}/prepared/approve` | Approves the text. It is sent later, when the fix is live: by the [release command](mcp.md#6-the-release-command), by an agent, or with `send`. Use it only when `outcome` is `resolved`, as the package's card does. The release command does not look for replies with another outcome. |
| `POST {prefix}/api/v1/board/reports/{feedbackReport}/prepared/edit` | Changes the text to `body`: required, at most `mcp.reply_max_chars` characters. An approved reply stays approved, now by this developer. |
| `POST {prefix}/api/v1/board/reports/{feedbackReport}/prepared/discard` | Discards it. The report stays open. |

Each one needs `fingerprint`, the value from `prepared.fingerprint`. It stands for the text the developer saw. When the reply has changed since, nothing is done and the answer is `409` with the code `changed`.

The answer is `200`, with the report.

## Agent keys

These routes are for developers who [connect a coding agent](mcp.md). Each developer sees and changes only their own keys. Where agents cannot connect (the MCP server is off, or `laravel/mcp` is not installed) the answer is `404`. A developer whose guard has no Eloquent user provider cannot have a key, and gets `403`.

`GET {prefix}/api/v1/agent-keys` lists the keys (`AgentKey[]`), the newest first:

<!-- tests/contract/agent-keys.json -->
```json
{
  "data": [
    {
      "id": 1,
      "name": "laptop",
      "level": "send",
      "created_at": "2026-06-01T08:10:00+00:00",
      "last_used_at": "2026-06-15T10:00:00+00:00"
    }
  ]
}
```

`POST {prefix}/api/v1/agent-keys` creates one:

```json
{ "name": "phone", "level": "drafts" }
```

`name` has at most 60 characters. `level` is one of `agents.levels` in the board's document. The answer is `201` (`IssuedAgentKey`):

<!-- tests/contract/agent-keys-issued.json -->
```json
{
  "data": {
    "key": {
      "id": 4,
      "name": "phone",
      "level": "drafts",
      "created_at": "2026-06-15T12:00:00+00:00",
      "last_used_at": null
    },
    "plain": "fbk_KEY",
    "command": "claude mcp add --transport http feedback-acme https://app.test/feedback-board/mcp --header \"Authorization: Bearer fbk_KEY\"",
    "json": "{\n    \"mcpServers\": {\n        \"feedback-acme\": {\n            \"type\": \"http\",\n            \"url\": \"https://app.test/feedback-board/mcp\",\n            \"headers\": {\n                \"Authorization\": \"Bearer fbk_KEY\"\n            }\n        }\n    }\n}"
  }
}
```

- `plain` is the key itself. Show it now: no other answer has it. `command` and `json` are the two ready texts for connecting an agent, with the key in them.
- A developer can have 10 keys. For one more, the answer is `409` with the code `limit`.

`POST {prefix}/api/v1/agent-keys/{id}/revoke` revokes a key, and answers `200` with the keys that are left. An id that is not one of the developer's own keys changes nothing and gets the same answer.

## Sending a request again

When a connection breaks, you cannot know whether the request arrived. Three routes let you send it again without doing the work twice: creating a report, a reporter's reply, and a developer's comment. Send a header with a new value for each new report, reply or comment, and the same value again when you repeat it:

```
Idempotency-Key: 5f0c2a8e-1b7d-4c39-9a52-6f1c7d2e8b40
```

A repeat creates nothing and notifies nobody. It gets `201` with the id from the first time.

- The value has 1 to 200 visible ASCII characters, without spaces. A UUID is a good choice. The package ignores any other value and handles the request as one without the header.
- The value belongs to one user, and to one report for a reply or a comment. It is remembered for one hour.
- A request that created nothing is not remembered, so you can correct it and use the same value again.
- The package does not compare the content. The same value with another text gives back the first one.
- While the first request is still running, a repeat waits for it, for 10 seconds at most. Then the answer is `409` with the code `busy`.
- The values are kept in the cache store of `destinations.lock_store`. With several servers, use a store they share.

The other routes ignore the header. A file that is sent again is stored again.

## Errors and status codes

| Status | When |
|---|---|
| `200` | The document you asked for, or the state after your change. |
| `201` | The report, the file, the comment, the label, the checklist, the task or the key was created. |
| `401` | Nobody is signed in on the pinned guard, or on any listed guard when there is no pin. Or the page was made for another user. |
| `403` | The user may not do this, is not the report's reporter or the comment's author, or sent a pin that does not verify. |
| `404` | There is no such report or comment, agents cannot connect (`/agent-keys`), or the app has not run the migration for [labels, due dates, members and checklists](#labels-due-dates-members-and-checklists). |
| `409` | The change was refused because something else happened first. See below. |
| `413` | The body is larger than the server accepts. The web server may answer this, and then it is not JSON. |
| `419` | The CSRF token is missing or expired. |
| `422` | Validation failed. The body is Laravel's `{ "message", "errors" }` shape. |
| `429` | Too many requests. The `Retry-After` header says how many seconds to wait. |

The `message` of a `403` or `404` can be empty. Show a text of your own.

### Refused changes

A `409` says why in `code`, and shows how things stand now in `data` (shortened here):

<!-- tests/contract/report-refused-answer.json -->
```json
{
  "message": "This report has changed since you opened it. This is how it stands now.",
  "code": "late",
  "data": { "id": 8, "status": "resolved", "asked_at": "2026-06-13T15:00:00+00:00" }
}
```

`message` is a sentence you can show. `data` is the whole document: put it in place of the one on the screen.

| Code | When | `data` |
|---|---|---|
| `late` | The answer came too late: the question is closed, or it is now about a newer resolution. | The report |
| `reopened` | The reporter reopened the report while the developer still saw it as resolved. | The board after a move, otherwise the report |
| `gone` | The prepared reply no longer waits: it was sent or discarded, its report has ended, or agents may no longer end reports. | The report |
| `gone` | The label, the checklist, the task or the person [is no longer there](#labels-due-dates-members-and-checklists). | The report, or the labels after a change to a label |
| `changed` | The prepared reply has changed since the developer saw it. `data` has the new text and its `fingerprint`. | The report |
| `changed` | A text was [edited](#change-a-text) in another window since. | The text |
| `closed` | The report of the text is closed or declined. | The text |
| `approver_gone` | The sender of the prepared reply may no longer manage the board. | The report |
| `busy` | Another request is changing the same thing. Try again in a moment. | The board or the report. Not there for a repeated request or a new agent key |
| `limit` | The developer already has 10 agent keys. | Not there |
| `expired` | The 30 minutes for adding files are over. For a report's file, `message` is in English in every language. | Not there |

## Rate limits

The limits count per user, by guard and user id. A request that is sent again counts too.

| Route | Limit | How to change it |
|---|---|---|
| Create | 10 a minute | The config key `api.rate_limit` (`feedback-board.api.rate_limit`). |
| Add a file to a report or a comment | 60 a minute, together | Fixed. |
| Reply, answer and [change a text](#change-a-text) | 20 a minute, together | Fixed. |

The other routes have no limit. The report form (Livewire) has no limit of its own.

## Caching

Every answer of these routes has `Cache-Control: no-store, private`. A path that does not exist and a body that is too large (`413`) are answered before the API, with the headers your app or web server gives them.

## Versioning

The version is the `v1` segment of the path. Adding a key, a field or a route does not change it. A breaking change is a new `v2` path beside it, and `v1` keeps working. The config documents have their own `v` key, which follows the same rule.

## The React button

The package ships a React button that uses this API. See [Inertia + React apps](../README.md#inertia--react-apps) in the README. For any other kind of app, the [shared screens](screens.md) are ready to use: the button, "My reports" and the board.

## For contributors

These two commands need a clone of the repository; `tests/` and `scripts/` are not in the installed package.

**The recorded answers.** `tests/contract/` holds answers of the API, recorded from the made-up reports in `scenario.json`. The tests compare the API with them, and the answers on this page too. When you change an answer on purpose, record them again and read the difference before you commit:

```bash
UPDATE_CONTRACT=1 vendor/bin/pest tests/Feature/Api/ReporterContractTest.php tests/Feature/Api/BoardContractTest.php
```

Three files there are written by hand. The PHP code and the screens each format a text (`markdown.json`) and choose a person's initial and colour (`people.json`) on their own, and both are tested with these cases. `plain-text.json` has texts with and without the signs of Markdown, for the servers.

**The words for relative times.** The `time` key comes from `resources/time/{language}.json`, and Carbon's translations are the source of those files. When you add a language, or Carbon's translations change, write the files again:

```bash
php scripts/time-tables.php
```
