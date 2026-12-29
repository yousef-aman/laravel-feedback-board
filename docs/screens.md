# Shared screens

The report button, "My reports" and the developer board are Livewire components by default. The shared screens are a second version of the same three that needs no Livewire on the page. They work the same in Blade, Livewire, Turbo and Inertia apps, with Vue, Svelte or React. There is nothing to install with npm and nothing to build.

Turn them on in your `.env`:

```dotenv
FEEDBACK_BOARD_SCREENS=shared
```

The config key is `screens`. Its default is `livewire`, and any value other than `shared` means `livewire`.

What changes:

| Where | With `shared` |
|---|---|
| `<x-feedback-board::launcher />` | Shows the shared button and form. The line in your layout stays as it is. |
| "My reports" (`/feedback-board/feedback`) | Shows the shared screen, at the same address. |
| The board (`/feedback-board/feedback/board`) | Shows the shared board, at the same address. It [does not have everything](#what-the-shared-board-does-not-have). |
| Inside a panel of Filament 4 or 5 | Nothing changes. Such a panel always shows the Livewire screens. |
| Inside one of [Filament's React panels](#filaments-react-panels) | The button works, and you can add both screens to the panel. |

The rest stays as it is: who may report, who is a developer, the route names, languages, colours, notifications and destinations. Livewire is still a requirement of the package, but a page with the shared screens does not load it.

If nothing changes on your pages, you probably have [views that you published](#views-you-published) before.

## Which version to choose

Choose `shared` when your pages do not use Livewire: an Inertia app, or a Blade app with other JavaScript or none. The shared button is less than 5 KB of JavaScript, compressed, and the form loads only when somebody points at the button or opens it.

Keep `livewire` when your developers need something that the shared board does not have. In a Livewire app both versions work, and there is no need to change.

For reporters, both versions can do the same. The setting is for the button and both pages together.

### What the shared board does not have

- **GitHub.** The "Send to GitHub" button, and the link to the issue.
- **Failed deliveries.** The message on a report that could not be sent to GitHub, Slack or your webhook.
- **AI triage.** The summary, the suggested type and priority, and the button to run it again.
- **The AI runner.** The "Send to agent" button, the progress and the suggested diff.
- **Captured server errors.** The errors that the reporter hit just before the report.

What starts by itself still works, as you configured it: a new report goes to Slack and your webhook, AI triage reads it, and replies are added to a GitHub issue that is already there. What a developer starts with one of these buttons is not possible from the shared board: opening a GitHub issue, running AI triage again, and sending a report to the runner.

If your developers need these, keep `livewire`, or give them the board in a panel of [Filament 4 or 5](../README.md#filament-integration), which has all of them whatever the setting is.

## Add the button

### Blade

Put the launcher in your layout, before `</body>`. It is the same line for both versions:

```blade
<x-feedback-board::launcher />
```

### Livewire

The same line. It also works with `wire:navigate`, but such a visit closes an open form. To keep the form open, with its text, put the launcher inside `@persist`:

```blade
@persist('feedback-board')
    <x-feedback-board::launcher />
@endpersist
```

If guests see the same layout, put this inside `@auth`. Otherwise the button stays on the page after a sign-out through `wire:navigate`.

### Turbo

The same line; it is tested with Turbo 8. A visit closes an open form, and a refresh by morphing does not. To keep the form open during visits as well, put the launcher inside an element that Turbo keeps:

```blade
<div id="feedback-board" data-turbo-permanent>
    <x-feedback-board::launcher />
</div>
```

Here too, put this inside `@auth` if guests see the same layout.

### Inertia with Vue, Svelte or React

Put the launcher in the root view, after `@inertia` (or `<x-inertia::app />`):

```blade
{{-- resources/views/app.blade.php --}}
<body>
    @inertia

    <x-feedback-board::launcher />
</body>
```

The button follows Inertia's visits: a report carries the address and the component of the page that is on the screen.

Inertia renders the root view only once, so the button must learn in another way that somebody has signed in or out. Share its configuration as a prop, and every visit brings it:

```php
// app/Http/Middleware/HandleInertiaRequests.php: the import at the top, the line inside share()
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;

'feedbackBoard' => fn () => FeedbackBoard::reportConfig(),
```

Whether you need the prop depends on `config/auth.php`. Count the guards with the driver `session`:

- **Exactly one**, as in a new Laravel app: the prop is optional. Without it, the button asks the server after a visit that is not a `GET` and that ends on another page component, as a sign-in or a sign-out usually does.
- **Any other number**, for example `web` and `admin`: the prop is required. Without it, the launcher shows nothing, and your log says which line is missing.

Without the prop, the button does not notice two things:

- **A sign-out that stays on the same page component.** Share the prop, or send the [refresh event](#events).
- **A change of language without a full page load.** Share the prop.

When the button asks after a sign-out, the server answers `401`, and Chrome shows that as an error in its console. Nothing is wrong then.

In a React app you can use the [React button](../README.md#inertia--react-apps) in place of the launcher. Use one of the two: with both, the page has two buttons.

### Filament

In a panel of Filament 4 or 5 there is nothing to do: the button and the pages stay the Livewire ones. For the new panels, which are made with React, see [Filament's React panels](#filaments-react-panels).

## Put a screen in a page of your own

"My reports" and the board can also be a part of one of your own pages. This works whatever the setting is.

### With Blade

```blade
@use('YousefAman\FeedbackBoard\Facades\FeedbackBoard')
@use('YousefAman\FeedbackBoard\Support\Ui')

@if ($config = FeedbackBoard::reportsConfig())
    <feedback-board-reports class="fb-scope">
        <script type="application/json">@json($config)</script>
    </feedback-board-reports>
    <script type="module" src="{{ Ui::scriptUrl('screens') }}"></script>
@endif
```

For the board, use `<feedback-board-kanban>` and `FeedbackBoard::boardConfig()`. Both methods return `null` for a user who may not open the screen, and for a guest.

For a page that shows nothing else, add the attribute `standalone` to the element. The screen then has a bar with your app's name and the "Back to the app" link, as on the package's own page. "My reports" has its own `<h1>`; for a page that has one already, add the attribute `no-heading`. The board has one only with `standalone`.

### With React

First link the package's UI into your app, as for the [React button](../README.md#inertia--react-apps). Then give the page its configuration, and draw the component:

```php
// routes/web.php
use Inertia\Inertia;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;

Route::get('/support', fn () => Inertia::render('support', [
    'reports' => FeedbackBoard::reportsConfig(),
]))->middleware('auth');
```

```tsx
// resources/js/pages/support.tsx
import { MyReports, type MyReportsProps } from '@yousefaman/feedback-board-ui/react'

export default function Support({ reports }: { reports: MyReportsProps['config'] | null }) {
    return reports && <MyReports config={reports} />
}
```

For the board, use `Board` and `FeedbackBoard::boardConfig()`. Both components take `standalone` too, and `MyReports` takes `heading={false}`. With server-side rendering, they appear once the page is hydrated.

Unlike the elements, the components are drawn in your page itself, so your page's CSS reaches them. Do not put them inside an element with a CSS `transform` or `filter`: the browser would keep their dialogs inside that element.

### With Vue or Svelte

Use the elements. The page needs the configuration and the address of the script:

```php
// routes/web.php
use Inertia\Inertia;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Support\Ui;

Route::get('/support', fn () => Inertia::render('support', [
    'reports' => FeedbackBoard::reportsConfig(),
    'screens' => Ui::scriptUrl('screens'),
]))->middleware('auth');
```

In Vue:

```vue
<!-- resources/js/pages/support.vue -->
<script setup>
import { computed, onMounted } from 'vue'

const props = defineProps({ reports: Object, screens: String })

// A Vue template leaves <script> out, so the element gets its configuration as HTML.
const config = computed(() => `<script type="application/json">${JSON.stringify(props.reports).replaceAll('<', '\\u003c')}<\/script>`)

onMounted(() => import(/* @vite-ignore */ props.screens))
</script>

<template>
    <feedback-board-reports v-if="reports" class="fb-scope" v-html="config"></feedback-board-reports>
</template>
```

Vue must know that the element is not one of its components, or it warns in the console:

```ts
// vite.config.ts
vue({
    template: {
        compilerOptions: { isCustomElement: (tag) => tag.startsWith('feedback-board-') },
    },
}),
```

In Svelte:

```svelte
<!-- resources/js/pages/support.svelte -->
<script>
    import { onMount } from 'svelte'

    let { reports, screens } = $props()

    const config = $derived(`<script type="application/json">${JSON.stringify(reports).replaceAll('<', '\\u003c')}<\/script>`)

    onMount(() => void import(/* @vite-ignore */ screens))
</script>

{#if reports}
    <feedback-board-reports class="fb-scope">{@html config}</feedback-board-reports>
{/if}
```

For the board, use `<feedback-board-kanban>` and `FeedbackBoard::boardConfig()`. The attributes `standalone` and `no-heading` work here too. With server-side rendering, both appear once the page is hydrated.

### Links to a report

Both screens open the report that the address names, for example `/support?report=15`, so put only one of them on a page. The package's own links still lead to its own pages. To send people to your page from the e-mails, use `FeedbackBoard::linkReportsUsing()` (see [Notification channels](../README.md#4-notification-channels)).

## Filament's React panels

Filament for Laravel PHP, Rust and Go, also called Filament Neo, draws its panels with React and Inertia. There is no Livewire on their pages, so they need the shared screens.

This Filament is not released yet, and a change in it can break what follows.

### In Laravel PHP

These steps are tested with Filament for Laravel PHP at commit `1222f49748` of the `5.x` branch (December 18, 2026).

Install the package [as in any app](../README.md#installation), and turn the shared screens on. Leave out `FeedbackBoardPlugin`: it is for Filament 4 and 5.

**The button.** Follow the steps for [Inertia](#inertia-with-vue-svelte-or-react): the launcher in your root view, and the prop `feedbackBoard`. In a panel the prop is always required. All pages of a panel, the sign-in page too, are one Inertia page component, so without the prop the button does not notice a sign-in.

**"My reports" and the board.** Their React components are in the package. Name them where your app names Filament's own, in the Vite plugin and in the `postinstall` script, then run `npm install`:

```ts
// vite.config.ts
filament({
    path: '../filament/ui',
    packages: [{ path: 'vendor/yousefaman/laravel-feedback-board/ui/filament' }],
}),
```

```json
{
    "scripts": {
        "postinstall": "filament-ui --path ../filament/ui --package-path vendor/yousefaman/laravel-feedback-board/ui/filament"
    }
}
```

On the server, one class gives both screens their configuration. A user who may not open a screen gets a `403`:

```php
// app/Filament/FeedbackScreen.php
namespace App\Filament;

use Closure;
use Filament\Context;
use Filament\Schemas\Components\Component;
use YousefAman\FeedbackBoard\Support\Ui;

class FeedbackScreen extends Component
{
    public function __construct(protected string $type, protected Closure $config) {}

    public function getType(): string
    {
        return $this->type;
    }

    public function getProps(Context $context): array
    {
        return [
            'script' => Ui::scriptUrl('screens'),
            'config' => ($this->config)() ?? abort(403),
        ];
    }
}
```

A second class gives the board a title in the user's language, and shows it in the navigation of developers only:

```php
// app/Filament/FeedbackBoardPage.php
namespace App\Filament;

use Filament\Page;
use Illuminate\Support\Facades\Gate;

class FeedbackBoardPage extends Page
{
    public function getTitle(): string
    {
        return __('feedback-board::feedback-board.board.title');
    }

    public function shouldRegisterNavigation(): bool
    {
        return Gate::allows('feedback-board.manage');
    }
}
```

A page without such a class takes its title from its slug, in English. "My reports" needs one too in either of these cases:

- **Your panel has another language.** Return `__('feedback-board::feedback-board.board.my_reports')` from `getTitle()`.
- **A rule of yours says [who can report](../README.md#choosing-who-can-report).** Return `FeedbackBoard::reportsConfig() !== null` from `shouldRegisterNavigation()`.

Then add both pages to the panel, and build your assets:

```php
// app/Providers/FilamentServiceProvider.php: the imports at the top, the pages inside pages([])
use App\Filament\FeedbackBoardPage;
use App\Filament\FeedbackScreen;
use Filament\Page;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;

Page::make('my-reports')->content([
    new FeedbackScreen('feedback-board-reports', FeedbackBoard::reportsConfig(...)),
]),
FeedbackBoardPage::make('feedback-board')->content([
    new FeedbackScreen('feedback-board-kanban', FeedbackBoard::boardConfig(...)),
]),
```

A panel without pages of its own has a dashboard, and `pages()` replaces it. To keep it, put `Page::make('dashboard')` before the two.

The form and the e-mails still link to the [package's own pages](#links-to-a-report). In a panel with the id `admin`, the routes to use in `FeedbackBoard::linkReportsUsing()` are `filament.admin.pages.my-reports` and `filament.admin.pages.feedback-board`.

### In Laravel for Rust

These steps are tested with Filament for Laravel Rust at commit `f501b186ab` of the `5.x` branch (December 23, 2026).

**The package.** Add the crate with `cargo add laravel-feedback-board`, and the package to your providers. For "Connect your agent" on the board, add the crate with [`--features mcp`](../rust/README.md#your-coding-agent), and set `FEEDBACK_BOARD_MCP=true`:

```rust
// src/app.rs: the import at the top, the provider first inside with_providers()
use feedback_board::FeedbackBoard;

providers.add(FeedbackBoard::<User>::new());
```

Your user model says who sends a report, and who the developers are. Then run your migrations:

```rust
// src/models/user.rs
use feedback_board::{FeedbackUser, Person};

impl FeedbackUser for User {
    fn feedback_person(&self) -> Person {
        Person::new(&self.name)
            .email(&self.email)
            .developer(self.is_admin)
    }
}
```

**The button.** Print it in your root view, after the page, and share the prop `feedbackBoard`. If your app shares props already, add this one to them:

```html
<!-- resources/views/app.html -->
{{ inertia }}
{{ feedback_board() }}
```

```rust
// src/http/middleware/handle_inertia_requests.rs
use laravel::http::Request;
use laravel::inertia::{self, Props, props};

pub struct HandleInertiaRequests;

impl inertia::Middleware for HandleInertiaRequests {
    async fn share(&self, request: &Request) -> laravel::Result<Props> {
        Ok(props! {
            feedbackBoard => feedback_board::button(request).await?,
        })
    }
}
```

In a panel the prop is always required. All pages of a panel, the sign-in page too, are one Inertia page component, so without the prop the button does not notice a sign-in.

**"My reports" and the board.** Their React components are in the crate. Name it where your app names Filament's own, in the Vite plugin and in the `postinstall` script, then run `npm install`:

```ts
// vite.config.ts
filament({
    path: '../filament/ui',
    packages: ['laravel-feedback-board'],
}),
```

```json
{
    "scripts": {
        "postinstall": "filament-ui --path ../filament/ui --package laravel-feedback-board"
    }
}
```

On the server, each screen is a page with one component. A user who may not open a screen gets a `403`:

```rust
// src/filament/feedback.rs
use filament::schemas::CustomComponent;
use filament::{Context, Page};

pub fn my_reports() -> Page {
    Page::new("my-reports").content([CustomComponent::new(
        "feedback-board-reports",
        |context: Context| async move {
            let screen = feedback_board::reports_screen(context.request()).await?;
            laravel::abort_if(screen.config.is_none(), 403)?;

            Ok(screen)
        },
    )])
}

pub fn board() -> Page {
    Page::new("feedback-board").content([CustomComponent::new(
        "feedback-board-kanban",
        |context: Context| async move {
            let screen = feedback_board::board_screen(context.request()).await?;
            laravel::abort_if(screen.config.is_none(), 403)?;

            Ok(screen)
        },
    )])
}
```

The navigation of a panel is the same for everyone who can enter it. So add the board to a panel that only developers can enter, if you have one, and build your assets:

```rust
// src/filament/admin.rs: the import at the top, the pages inside pages([])
use crate::filament::feedback;

feedback::my_reports(),
feedback::board(),
```

A panel without pages of its own has a dashboard, and `pages()` replaces it. To keep it, put `Page::new("dashboard")` before the two.

If your only panel is for everyone, keep the board out of the navigation. Developers get a link to it at the top of "My reports":

```rust
// src/filament/account.rs: the imports at the top, the pages inside pages([])
use filament::actions::Action;
use filament::{Color, Context};

use crate::filament::feedback;

feedback::my_reports().header_actions([Action::new("feedback-board")
    .label("Feedback board")
    .color(Color::Gray)
    .url("/account/feedback-board")
    .visible(|context: Context| async move {
        let board = feedback_board::board_screen(context.request()).await?;

        Ok(board.config.is_some())
    })]),
feedback::board().register_navigation(false),
```

A page takes its title from its slug, in English. For a panel in another language, give both pages a title with `title()`.

The form and the e-mails still link to the [package's own pages](#links-to-a-report). A guest who opens one of them needs a sign-in page that Laravel knows. If your app only has the one of a panel, name a route that leads to it:

```rust
// src/filament/feedback.rs: with the address of "My reports" in your panel
use laravel::http::Redirect;

#[laravel::auth::page(login)]
pub async fn login() -> Redirect {
    Redirect::to("/account/my-reports")
}
```

```rust
// src/app.rs: inside routing.web()
route.get("/login", feedback::login);
```

After the sign-in, this guest sees "My reports", not the report that the link names.

### In Laravel for Go

These steps are tested with Filament for Laravel Go at commit `f501b186ab` of the `5.x` branch (December 23, 2026).

**The package.** Add the module with `go get github.com/yousef-aman/laravel-feedback-board/go`, and the package to your packages. For "Connect your agent" on the board, add the [MCP server](../go/README.md#your-coding-agent) to it as well, and set `FEEDBACK_BOARD_MCP=true`:

```go
// bootstrap/app.go: the import at the top, the package inside Packages
import feedbackboard "github.com/yousef-aman/laravel-feedback-board/go"

feedbackboard.New[models.User](),
```

Your user model says who sends a report, and who the developers are. Then run your migrations:

```go
// models/user.go
import feedbackboard "github.com/yousef-aman/laravel-feedback-board/go"

func (u User) FeedbackPerson() feedbackboard.Person {
	return feedbackboard.Person{
		Name:      u.Name,
		Email:     u.Email,
		Developer: u.IsAdmin,
	}
}
```

**The button.** Print it in your root view, after the page, and share the prop `feedbackBoard`. If your app shares props already, add this one to them:

```html
<!-- resources/views/app.html -->
{{.Body}}
{{feedbackBoard}}
```

```go
// bootstrap/app.go: the imports at the top, Share in your Inertia middleware, the function at the end
import (
	"go.laravel.com/inertia"
	"go.laravel.com/web"
)

stack.Web.Append(inertia.Middleware{Share: share})

func share(*web.Request) (inertia.Props, error) {
	return inertia.Props{
		"feedbackBoard": inertia.Lazy(feedbackboard.Button),
	}, nil
}
```

In a panel the prop is always required. All pages of a panel, the sign-in page too, are one Inertia page component, so without the prop the button does not notice a sign-in.

**"My reports" and the board.** Their React components are in the module. Name it where your app names Filament's own, in the Vite plugin and in the `postinstall` script, then run `npm install`:

```ts
// vite.config.ts
filament({
    path: '../filament/ui',
    packages: ['github.com/yousef-aman/laravel-feedback-board/go'],
}),
```

```json
{
    "scripts": {
        "postinstall": "filament-ui --path ../filament/ui --package github.com/yousef-aman/laravel-feedback-board/go"
    }
}
```

On the server, each screen is a page with one component. A user who may not open a screen gets a `403`:

```go
// filament/feedback/feedback.go
package feedback

import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
	feedbackboard "github.com/yousef-aman/laravel-feedback-board/go"
	"go.laravel.com/auth"
)

type screen struct {
	name string
	load func(ctx context.Context) (feedbackboard.Screen, error)
}

var _ filament.Renderer = screen{}

func (s screen) Node() filament.Node {
	return filament.Node{Type: s.name}
}

func (s screen) Render(ctx *filament.Context) (filament.Node, error) {
	props, err := s.load(ctx)
	if err == nil {
		err = auth.Allow(props.Config != nil)
	}

	return filament.Node{Type: s.name, Props: props}, err
}

func MyReports() *filament.Page {
	return filament.NewPage("my-reports").Content([]filament.Component{
		screen{"feedback-board-reports", feedbackboard.ReportsScreen},
	})
}

func Board() *filament.Page {
	return filament.NewPage("feedback-board").Content([]filament.Component{
		screen{"feedback-board-kanban", feedbackboard.BoardScreen},
	})
}
```

The navigation of a panel is the same for everyone who can enter it. So add the board to a panel that only developers can enter, if you have one, and build your assets:

```go
// filament/admin/panel.go: the import at the top, the pages inside Pages()
import "app/filament/feedback"

feedback.MyReports(),
feedback.Board(),
```

A panel without pages of its own has a dashboard, and `Pages()` replaces it. To keep it, put `filament.NewPage("dashboard")` before the two.

If your only panel is for everyone, keep the board out of the navigation. Developers get a link to it at the top of "My reports":

```go
// filament/account/panel.go: the imports at the top, the pages inside Pages()
import (
	"github.com/filamentphp/filament-laravel-go/actions"
	feedbackboard "github.com/yousef-aman/laravel-feedback-board/go"

	"app/filament/feedback"
)

feedback.MyReports().HeaderActions(
	actions.NewAction("feedback-board").
		Label("Feedback board").
		Color(filament.ColorGray).
		URL("/account/feedback-board").
		Visible(func(ctx *filament.Context) (bool, error) {
			board, err := feedbackboard.BoardScreen(ctx)

			return board.Config != nil, err
		}),
),
feedback.Board().RegisterNavigation(false),
```

A page takes its title from its slug, in English. For a panel in another language, give both pages a title with `Title()`.

The form and the e-mails still link to the [package's own pages](#links-to-a-report). A guest who opens one of them needs a sign-in page that Laravel knows. If your app only has the one of a panel, name a route that leads to it:

```go
// routes/web.go: inside Web(), with the address of "My reports" in your panel
route.Redirect("/login", "/account/my-reports").Name("login")
```

After the sign-in, this guest sees "My reports", not the report that the link names.

### Colour and width

Both rules are optional and belong in the theme of your panel. The first gives the button and the screens the panel's primary colour, and the second gives the board the whole width of the window:

```css
/* resources/css/filament/admin/theme.css */
:root {
    --fb-accent: var(--fi-button-bg);
    --fb-accent-hover: var(--fi-button-hover-bg);
}

:root:has(feedback-board-kanban) {
    --fi-content-width: none;
}
```

If the primary colour is a light one, set `--fb-accent-contrast`, the colour of the text on it, to a dark one.

## Colours, dark mode and position

The colour properties, such as `--fb-accent`, and `FEEDBACK_BOARD_THEME` work as they do for the Livewire screens. See [Styling & theming](../README.md#styling--theming).

The shared button is drawn in a shadow root, where a rule of your page for `.fb-launcher` does not reach it. Use `::part(launcher)`, for example to move the button up:

```css
feedback-board-button::part(launcher) {
    inset-block-end: 6rem;
}
```

`inset-block-end` is the distance from the bottom of the page, and `inset-inline-end` the distance from the side: the right one in a left-to-right language, the left one in a right-to-left language.

## Views you published

If you published the package's views (`--tag=feedback-board-views`), your app uses your copies. Copies from before this setting do not know it, so they keep showing the Livewire screens. Delete these three, if you have them:

- `resources/views/vendor/feedback-board/components/launcher.blade.php`
- `resources/views/vendor/feedback-board/pages/feedback.blade.php`
- `resources/views/vendor/feedback-board/pages/board.blade.php`

The shared screens themselves are not Blade views, so your copies of the other views do not change them. Your published translations do.

## Events

Both are events on `document`.

| Event | Who sends it | What it does |
|---|---|---|
| `feedback-board:refresh` | Your own code | The shared button asks the server again who is signed in. Send it after a sign-in or a sign-out that loads no new page. It needs [exactly one session guard](#inertia-with-vue-svelte-or-react). |
| `feedback-board:sent` | The shared button and the React button | It says that a report was sent. `event.detail.id` is the report's number. "My reports" and the board load their list again when they are on the same page. The "New report" button inside "My reports" does not send it. |

```js
document.dispatchEvent(new Event('feedback-board:refresh'))

document.addEventListener('feedback-board:sent', (event) => {
    console.log(`Report ${event.detail.id} was sent.`)
})
```

## Content Security Policy

Everything comes from your own app's address, so `default-src 'self'` is enough for the screens to work. A stricter policy needs these:

| Directive | For |
|---|---|
| `script-src 'self'` | The scripts. |
| `style-src 'self'` | The stylesheet. |
| `connect-src 'self'` | The requests to the package's API. |
| `img-src 'self' blob:` | The images of a report. `blob:` is for the preview of a picture that the user has just chosen: without it, an icon takes its place. |

When you use Laravel's Vite CSP nonce (`Vite::useCspNonce()`), the launcher and the package's pages put it on their tags, so the nonce can take the place of `'self'` for scripts and styles. In a page of your own, add `nonce="{{ Vite::cspNonce() }}"` to the `<script>` tag with the `src`.

## The Back button after a sign-out

Livewire tells browsers not to store a page that has a Livewire component (`Cache-Control: no-store`). If the launcher was the only one on a page, the page loses this header with `shared`, and a browser can show the page again with the Back button after a sign-out. The package's own pages keep the header.

The button, "My reports" and the board then ask the server again, and what they showed goes away when somebody else, or nobody, is signed in. The rest of the page stays as it was, and so does the button's form in an app with more than one session guard.

If that matters for your pages, let Laravel add the header:

```php
// routes/web.php
Route::middleware(['auth', 'cache.headers:no_store;private'])->group(function () {
    // your pages
});
```

In an Inertia app, add it to every page behind the sign-in: the browser keeps the document that was loaded first.

## After an upgrade

There is nothing to do. The addresses of the scripts and the stylesheet change with the files, so browsers load the new ones.

If you import the React button or the React components, or have a screen in one of [Filament's React panels](#filaments-react-panels), build your assets again: they are a part of your own build.

## If something does not work

| What you see | What to do |
|---|---|
| The setting changes nothing. | Run `php artisan config:clear`, then look for [views that you published](#views-you-published). |
| An Inertia app has no button. | Look for "Feedback Board shows no report button on Inertia pages" in your log, and [share the prop](#inertia-with-vue-svelte-or-react). |
| The button says "This could not be loaded." | The file with the form did not arrive. Click again; if it stays, look at the browser's console for a blocked address. |
| A text field has no buttons for bold, lists and links. | Run the new migrations (`php artisan vendor:publish --tag=feedback-board-migrations`, then `php artisan migrate`). If they have run, look at the browser's console for a blocked address: the editor is a script of its own. |
| No report can be sent, and the browser's network tab shows `419` each time. | Your app probably sends no `XSRF-TOKEN` cookie. Add `<meta name="csrf-token" content="{{ csrf_token() }}">` to the `<head>` of the page. |

The files are built for Chrome and Edge 111, Firefox 114 and Safari 16.4, and newer versions of them.

## For contributors

The commands need a clone of the repository; `ui/` is in the installed package, but the build script is not.

The scripts in `resources/dist` are built from `ui/`, and they are committed, so nobody who installs the package has to build them. After a change in `ui/`, or a new version of React or Vite, build them again and commit them with the change:

```bash
npm ci
npm run build
```

`npm run build -- --check` writes nothing and fails when the committed files are not what `ui/` gives. The tests on GitHub run it.
