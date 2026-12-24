# Report API

Contract version: v1

The package has a small JSON API that creates a report and takes its files. The React report button uses it, and so can any other client that runs in the reporter's browser session. It does the same work as the report form: the same checks, the same storage, the same notifications.

This page describes the API so you can call it from another front end. Its shape is versioned: the version is the `v1` in the path.

## Who may call it

The API is not public. A request must come from a signed-in reporter, in the same session the package's pages use.

- **Session.** The routes use your `route_middleware`, so the session, the guards in `auth.guards` and CSRF protection are the same as for the package's pages. Send the session cookie and the CSRF token (for example the `X-XSRF-TOKEN` header). Without a valid token the answer is `419`. On Laravel 13, a same-origin request from the browser passes the CSRF check by its origin, even without a valid token. So when the session has ended, expect `401` as well as `419`.
- **Guards.** A client that sends to the URL from the [config document](#the-config-document) is handled as the user of one guard. See [The pinned guard and locale](#the-pinned-guard-and-locale).
- **Ability.** The user must pass the `create` ability on the report model (the `feedback-board.report` gate). If not, the answer is `403`.
- **Errors are JSON.** Every error from these routes is JSON, even when the request sent no `Accept` header. A guest gets a JSON `401`, not a redirect to the login page.

## Routes

`{prefix}` is your `route_prefix` (`feedback-board` by default).

| Method and path | Name | What it does |
|---|---|---|
| `POST {prefix}/api/v1/reports` | `feedback-board.api.v1.reports.store` | Creates a report. |
| `POST {prefix}/api/v1/reports/{report}/attachments` | `feedback-board.api.v1.reports.attachments.store` | Adds one file to a report. |

## The config document

`FeedbackBoard::reportConfig()` returns an array that describes what the signed-in user may do, or `null` for a user who may not report and has no reports. An Inertia app shares it as the prop `feedbackBoard`; another client can read it from any page you render for the reporter.

There are two variants. `access` tells them apart.

For `access: "form"` (the user may report):

```json
{
  "v": 1,
  "access": "form",
  "theme": "class",
  "dir": "ltr",
  "urls": {
    "reports": "https://app.test/feedback-board/api/v1/reports?guard=web&locale=en&signature=9c1f…",
    "my_reports": "https://app.test/feedback-board/feedback",
    "stylesheet": "https://app.test/feedback-board/assets/stylesheet?id=3f2a9c1d0b7e"
  },
  "attachments": {
    "max_files": 10,
    "max_kb": 2048,
    "extensions": ["jpg", "jpeg", "png", "gif", "webp", "pdf", "txt", "log"]
  },
  "types": [
    { "value": "bug", "label": "Bug", "hint": "Something doesn't work as it should", "icon": "exclamation-triangle" }
  ],
  "strings": { "launcher": "Report an issue", "heading": "Report an issue" }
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
| `strings` | object | The texts the button and form show, already translated. |

Rules:

- Keys are snake_case.
- `v` is an integer. Adding a key does not change it. Removing or renaming a key, or changing what one means, does. Readers ignore keys they do not know.
- `strings` is display text, already translated for the request's locale from the package's language files, so your own translations apply. The set of keys in `strings` can grow in any release: show the ones you know, and do not depend on the others. A text that the browser completes keeps a placeholder such as `:name`, `:size`, `:current`, `:total`, `:percent` or `:names`. Replace each one in a single pass.
- The document holds nothing secret and never carries the reporter's name, e-mail or report context.
- All URLs are absolute and keep your app's path prefix when the app is served from a sub-directory.

## The pinned guard and locale

A package route does not know which page a request came from. So the page decides, and `urls.reports` carries the decision in its query:

| Query key | Value |
|---|---|
| `guard` | The guard the page's user was found on. |
| `locale` | The locale of the page. |
| `signature` | A signature of the two, made with your app key. |

What to do: send to the URLs you are given, unchanged. Do not build the query yourself, do not reorder it and do not drop a key.

What the server does:

- **A request with a valid pin** is handled as the user of that guard, and nobody else. If nobody is signed in on that guard, the answer is `401`. The app locale is set to `locale` for that request, so validation messages and notifications use it.
- **A request with a pin that does not verify** (a key is missing, or the guard or locale was changed) gets `403`. This applies when any one of the three keys is present.
- **A request with no pin** is handled like the package's standalone pages: the guards in `auth.guards` (or the default guard), and the route's own locale.

The signature covers the guard and the locale only, not the user. Whoever holds the session on that guard when the request arrives is the reporter.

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
| `page.url` | Optional. The URL of the page. It is used when it is a string of 1 to 2048 characters; otherwise the `Referer` header is used. |
| `page.inertia.component` | Optional. The Inertia component name. See [`page.inertia` in the report context](report-context.md#inertia-pages). |

`page` is context, and context never costs a report. Anything under `page` that is missing, malformed or too long is ignored; it is never a validation error. Unknown fields are ignored too.

Response `201`:

```json
{
  "data": {
    "id": 42,
    "url": "https://app.test/feedback-board/feedback?report=42",
    "attachments": {
      "url": "https://app.test/feedback-board/api/v1/reports/42/attachments?guard=web&locale=en&signature=4be0…",
      "max_files": 10,
      "open_until": "2026-12-20T05:30:00+00:00"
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

`POST {prefix}/api/v1/reports/{report}/attachments`, as `multipart/form-data` with one field, `file`. Send one file per request.

- Only the reporter of the report may add a file. Anyone else gets `403`.
- Files can be added for 30 minutes after the report was created (`data.attachments.open_until`). Later, the answer is `409`.
- A report may have at most `max_files` files. One more gets `422`, with the message on `file`.
- The file is checked and stored by the same code as the report form, so its type and size rules are the ones in `attachments` of the config document. A file that fails them gets `422`.
- The report's first image becomes its cover, so send the file you want as the cover first. The order of the requests decides it.

Response `201`:

```json
{ "data": { "id": 7, "name": "screenshot.png", "size": 48211 } }
```

`size` is what was stored, in bytes. A JPEG, PNG or WebP image is stored without its metadata (`attachments.strip_metadata` in the config), so it can be smaller than the file you sent.

## Errors and status codes

| Status | When |
|---|---|
| `201` | The report or the file was created. |
| `401` | Nobody is signed in on the pinned guard, or on any listed guard when there is no pin. |
| `403` | The user may not report, is not the report's reporter, or sent a pin that does not verify. |
| `409` | The window for adding files has closed. |
| `413` | The body is larger than the server accepts. The web server may answer this, and then it is not JSON. |
| `419` | The CSRF token is missing or expired. |
| `422` | Validation failed. The body is Laravel's `{ "message", "errors" }` shape. |
| `429` | Too many requests. |

## Rate limits

Both limits count per user, by guard and user id.

| Route | Limit | How to change it |
|---|---|---|
| Create | 10 a minute | The config key `api.rate_limit` (`feedback-board.api.rate_limit`). |
| Add a file | 60 a minute | Fixed. |

The report form (Livewire) has no limit of its own.

## Versioning

The version is the `v1` segment of the path. Adding a key, a field or a route does not change it. A breaking change is a new `v2` path beside it, and `v1` keeps working. The config document has its own `v` key, which follows the same rule.

## The React button

The package ships a React button that uses this API. See [Inertia + React apps](../README.md#inertia--react-apps) in the README.
