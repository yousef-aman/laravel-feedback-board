<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Api;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use YousefAman\FeedbackBoard\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Services\AttachmentStorage;
use YousefAman\FeedbackBoard\Support\AgentKeyAccess;
use YousefAman\FeedbackBoard\Support\Time;
use YousefAman\FeedbackBoard\Support\Ui;

/** What the two ready screens start from: `ReportsScreenConfig` and `BoardScreenConfig` in ui/core/contract.ts. */
final class ScreenConfig
{
    private const SCRIPTS = ['latin' => 'Latn', 'cyrillic' => 'Cyrl'];

    /** @return array<string, mixed>|null */
    public static function reports(FeedbackBoard $board): ?array
    {
        $button = ReportConfig::build($board);

        return $button === null ? null : [
            ...self::shared($board, ScreenStrings::reports()),
            'form' => $button['access'] === 'form' ? $button : null,
        ];
    }

    /** @return array<string, mixed>|null */
    public static function board(FeedbackBoard $board): ?array
    {
        $user = $board->user();
        $gate = Gate::forUser($user);

        // The board's page asks for the first; the board on it for the second.
        if ($user === null || $gate->denies('viewAny', FeedbackItem::class) || $gate->denies('feedback-board.manage')) {
            return null;
        }

        return [
            ...self::shared($board, ScreenStrings::board()),
            'agents' => AgentKeyAccess::allows($user) ? ['levels' => array_column(AgentKeyAccess::levels(), 'value')] : null,
            'planning' => FeedbackItem::storesPlans(),
        ];
    }

    /**
     * @param  array<string, mixed>  $strings
     * @return array<string, mixed>
     */
    private static function shared(FeedbackBoard $board, array $strings): array
    {
        $locale = self::tag(app()->getLocale());

        return [
            'v' => 1,
            'theme' => Ui::theme(),
            'dir' => __('feedback-board::feedback-board.dir'),
            'locale' => $locale,
            'app' => ['name' => config('app.name'), 'url' => url('/')],
            'api' => [
                'url' => Str::beforeLast(route('feedback-board.api.v1.reports.index'), '/reports'),
                'query' => http_build_query(ReportPin::query($board->resolveUser()['guard'], app()->getLocale())),
            ],
            'urls' => ['stylesheet' => Ui::stylesheetUrl()],
            'images' => self::images(app(AttachmentStorage::class)),
            'editor' => EditorConfig::build(),
            'time' => Time::table($locale),
            'strings' => $strings,
        ];
    }

    /** @return array{max_files: int, max_kb: int, extensions: list<string>}|null */
    private static function images(AttachmentStorage $storage): ?array
    {
        $extensions = $storage->imageMimes();

        return $extensions === [] ? null : [
            'max_files' => $storage->maxFiles(),
            'max_kb' => $storage->directLimitKb(),
            'extensions' => $extensions,
        ];
    }

    /** A locale as a BCP 47 tag: "pt_BR" is "pt-BR", and "sr_RS@latin" is "sr-Latn-RS". */
    private static function tag(string $locale): string
    {
        [$tag, $modifier] = explode('@', strtr($locale, '_', '-').'@');
        $script = self::SCRIPTS[strtolower($modifier)] ?? null;

        return $script === null ? $tag : preg_replace('/^[^-]+/', '$0-'.$script, $tag);
    }
}
