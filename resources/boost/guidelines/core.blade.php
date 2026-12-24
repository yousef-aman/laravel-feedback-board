## Feedback Board (yousefaman/laravel-feedback-board)

Users report bugs and requests from a launcher in the app. Developers work the reports on a board. The reporter of a resolved report is asked whether it is fixed, and "Not yet" reopens it. Set the package up like this:

- Install with `composer require yousefaman/laravel-feedback-board`, then run `php artisan feedback-board:install`. It publishes the config and the migrations and offers to run them. The command is hidden from `php artisan list`, so type it in full. Running it again is safe.
- Put the `<x-feedback-board::launcher />` component in the layout that signed-in users see. It shows nothing to guests, so a shared layout needs no check.
- In an Inertia + React app, run `npm install ./vendor/yousefaman/laravel-feedback-board/ui`, share `'feedbackBoard' => fn () => FeedbackBoard::reportConfig()` in `HandleInertiaRequests::share()`, and render `<ReportButton />` from `@yousefaman/feedback-board-ui/inertia` in the authenticated layout.
- In an Inertia app with Vue or Svelte, or wherever pages have no Livewire, set `FEEDBACK_BOARD_SCREENS=shared` instead: `<x-feedback-board::launcher />` (in an Inertia app, in the root view `resources/views/app.blade.php`) and the package's pages then need no Livewire, and there is nothing to install or build. An Inertia app with several session guards must also share the `feedbackBoard` prop. The board then has no GitHub button, AI triage, runner or captured server errors.
- Nobody is a developer until you say who is. In `AppServiceProvider::boot()`, call `FeedbackBoard::resolveDevelopersUsing(fn ($user) => ...)` (the facade is `YousefAman\FeedbackBoard\Facades\FeedbackBoard`) and return a boolean. Never put a closure in `config/feedback-board.php`: it breaks `php artisan config:cache`.
- In a Filament panel, add `FeedbackBoardPlugin::make()` (from `YousefAman\FeedbackBoard\Filament`) with `->plugin(...)` on the panel. Without Filament the package serves its own pages.
- Optional MCP server: it lets a developer's own coding agent read reports, write internal notes and link pull requests. Run `composer require laravel/mcp` (a normal dependency, not `--dev`, because the server runs in production), set `FEEDBACK_BOARD_MCP=true`, and let each developer create a key under "Connect your agent" on the board.
- Outcomes are off by default. `FEEDBACK_BOARD_MCP_OUTCOMES` is the most any key may do: `off`, `drafts` or `send`. At `drafts` or above the agent can prepare the reply that ends a report, set a priority and attach an after image; a person approves the reply on the board before the reporter sees it. Each key's own level can only be lower.

For work on a report (fix it, look at it, go through the open reports), use the `feedback-board-reports` skill.
