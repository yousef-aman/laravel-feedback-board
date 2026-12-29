<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use YousefAman\FeedbackBoard\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\FeedbackItem;

final class Ui
{
    /** @var list<string> */
    public const THEMES = ['class', 'system', 'light', 'dark'];

    private static ?string $stylesheetPath = null;

    private static ?string $scriptDirectory = null;


    /** @internal Test seam: simulates an install whose built stylesheet is missing. */
    public static function useStylesheetPath(?string $path): void
    {
        self::$stylesheetPath = $path;
    }

    /** @internal Test seam: simulates an install whose built scripts are others, or missing. */
    public static function useScriptDirectory(?string $directory): void
    {
        self::$scriptDirectory = $directory;
    }

    public static function stylesheetPath(): string
    {
        return self::$stylesheetPath ?? dirname(__DIR__, 2).'/resources/dist/feedback-board.css';
    }

    public static function stylesheetVersion(): string
    {
        return self::version(self::stylesheetPath());
    }

    // Absolute, like Livewire's own script URL: a root-relative route() drops a sub-directory base path.
    public static function stylesheetUrl(): string
    {
        return route('feedback-board.assets.css', ['id' => self::stylesheetVersion()]);
    }

    public static function scriptPath(string $name): string
    {
        return (self::$scriptDirectory ?? dirname(__DIR__, 2).'/resources/dist')."/{$name}.js";
    }

    public static function scriptVersion(string $name): string
    {
        return self::version(self::scriptPath($name));
    }

    /** The address of a built script of the shared screens: `button`, `form`, `screens` or `editor`. */
    public static function scriptUrl(string $name): string
    {
        return route('feedback-board.assets.script', ['script' => $name, 'id' => self::scriptVersion($name)]);
    }

    // Not memoized: long-lived workers (Octane) can outlive a package upgrade, and hashing even the
    // largest file takes half a millisecond. A missing file (an install that stripped resources/dist)
    // must leave host pages unstyled, not fail every page with a 500.
    private static function version(string $path): string
    {
        return is_file($path) ? substr((string) md5_file($path), 0, 12) : 'missing';
    }

    /** Whether the launcher and the standalone pages show the screens that need no Livewire on the page. */
    public static function sharedScreens(): bool
    {
        $screens = config('feedback-board.screens');

        return is_string($screens) && strtolower(trim($screens)) === 'shared';
    }

    /** The same for the launcher on this page: a Filament panel keeps the Livewire one. */
    public static function sharedLauncher(): bool
    {
        return self::sharedScreens() && ! self::insidePanel();
    }

    /**
     * What <feedback-board-button> gets: the configuration, null for a visitor without access, and the
     * address that gives it again. Null when the launcher prints nothing.
     *
     * @return array{config: array<string, mixed>|null, config_url: string|null}|null
     */
    public static function launcherElement(): ?array
    {
        // The adapter's middleware shares at least `errors` on every page it handles.
        $props = class_exists(\Inertia\Inertia::class) ? \Inertia\Inertia::getShared() : [];
        $url = self::configUrl();

        if ($props !== [] && $url === null && ! array_key_exists('feedbackBoard', $props)) {
            self::warnAboutInertia();

            return null;
        }

        $config = app(FeedbackBoard::class)->reportConfig();

        // An Inertia layout is rendered once: its button must be there before a visitor signs in.
        return $config === null && $props === [] ? null : ['config' => $config, 'config_url' => $url];
    }

    // Only with a single session guard: otherwise the page's own request alone knows which one it belongs to.
    private static function configUrl(): ?string
    {
        $guards = array_filter((array) config('auth.guards'), fn ($guard) => ($guard['driver'] ?? null) === 'session');

        return count($guards) === 1 ? route('feedback-board.api.v1.config', ['lang' => app()->getLocale()]) : null;
    }

    private static function warnAboutInertia(): void
    {
        // The launcher is on every page. Where the cache does not work the log has it that often.
        if (! rescue(fn () => Cache::add('feedback-board:inertia-warning', true, now()->addHour()), true, false)) {
            return;
        }

        Log::warning('Feedback Board shows no report button on Inertia pages: unless the app has exactly one session guard, its pages must share the configuration. Add this line to HandleInertiaRequests::share(): \'feedbackBoard\' => fn () => FeedbackBoard::reportConfig(),');
    }

    /** @param  array<string, mixed>  $document */
    public static function inlineJson(array $document): string
    {
        return json_encode($document, JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    public static function theme(): string
    {
        $theme = config('feedback-board.ui.theme', 'class');

        if (is_string($theme)) {
            $theme = strtolower(trim($theme));
        }

        return in_array($theme, self::THEMES, true) ? $theme : 'class';
    }

    // For the standalone pages' <meta name="color-scheme">. With `class` there is no host page to
    // set the dark class, so the standalone pages are light; `system` follows the OS.
    public static function colorScheme(): string
    {
        return match (self::theme()) {
            'dark' => 'dark',
            'system' => 'light dark',
            default => 'light',
        };
    }

    // Allow-list: only http(s) URLs may become an href (meta.url comes from a client-controlled header).
    public static function safeUrl(mixed $url): ?string
    {
        if (! is_string($url)) {
            return null;
        }

        $scheme = parse_url($url, PHP_URL_SCHEME);

        return is_string($scheme) && in_array(strtolower($scheme), ['http', 'https'], true) ? $url : null;
    }

    /**
     * What the current user may do as a reporter: 'form' (send reports and follow them), 'reports'
     * (follow earlier reports only: may not report, but has reports) or null (nothing, a guest
     * included). The launcher, "My reports" and its "New report" actions all read it.
     */
    public static function reporterAccess(): ?string
    {
        $board = app(FeedbackBoard::class);
        $user = $board->user();

        if ($user === null) {
            return null;
        }

        if ($board->canReport($user)) {
            return 'form';
        }

        return FeedbackItem::query()->ownedBy($user)->exists() ? 'reports' : null;
    }

    /** "My reports": the panel page inside a Filament panel that enables it, else the standalone page. */
    public static function reportsUrl(?int $reportId = null): string
    {
        $url = self::panelReportsUrl() ?? route('feedback-board.page');

        return $reportId === null ? $url : self::reportLink($url, $reportId);
    }

    /** @internal Whether the panels of Filament 4 or 5, which are Livewire, run in this app. */
    public static function livewirePanels(): bool
    {
        // Not by class: Filament may be installed but not booted. Its React panels have a provider of this name too, but not the binding.
        return app()->providerIsLoaded(\Filament\FilamentServiceProvider::class) && app()->bound('filament');
    }

    private static function insidePanel(): bool
    {
        return self::livewirePanels() && \Filament\Facades\Filament::getCurrentPanel() !== null;
    }

    private static function panelReportsUrl(): ?string
    {
        if (! self::insidePanel() || ! \YousefAman\FeedbackBoard\Filament\FeedbackBoardPlugin::current()?->hasMyReports()) {
            return null;
        }

        // A tenant panel's pages without a tenant (profile, tenant registration, e-mail verification)
        // cannot build the panel URL, which needs {tenant}.
        if (\Filament\Facades\Filament::getCurrentPanel()?->hasTenancy() && \Filament\Facades\Filament::getTenant() === null) {
            return null;
        }

        return \YousefAman\FeedbackBoard\Filament\Pages\MyFeedbackPage::getUrl();
    }

    /** Appends the deep-link query that opens one report. */
    public static function reportLink(string $base, int $reportId): string
    {
        return $base.(str_contains($base, '?') ? '&' : '?').'report='.$reportId;
    }
}
