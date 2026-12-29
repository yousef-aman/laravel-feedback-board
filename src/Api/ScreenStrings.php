<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Api;

use Illuminate\Support\Arr;

/** The texts a ready screen prints, nested as in the language file: whole groups, or single texts of one. */
final class ScreenStrings
{
    private const SHARED = [
        'close', 'files', 'type', 'images', 'status', 'role', 'answer', 'composer', 'edit', 'standalone', 'screens',
        'outcomes.edit', 'outcomes.save', 'outcomes.cancel', 'form.title',
        'form.uploading', 'form.max_files_reached', 'form.file_too_large', 'form.file_type_not_allowed', 'form.error_session',
    ];

    private const REPORTS = [
        'reports', 'item', 'form.cancel',
        'board.my_reports', 'board.new_report', 'board.empty_reports',
    ];

    private const BOARD = [
        'priority', 'activity.someone', 'activity.sentence', 'kanban', 'numbers', 'detail', 'agents', 'outcomes', 'board', 'plan',
        'item.description', 'item.no_description', 'destinations.pull_request',
    ];

    /** Of those groups, what only the Livewire board or the server says. */
    private const ELSEWHERE = [
        'detail.send_github', 'detail.send_github_confirm', 'detail.github_queued', 'board.context_errors', 'outcomes.image_type_unknown', 'plan.gone', 'outcomes.gone',
    ];

    /** @return array<string, mixed> */
    public static function reports(): array
    {
        return self::tree(self::REPORTS);
    }

    /** @return array<string, mixed> */
    public static function board(): array
    {
        return Arr::except(self::tree(self::BOARD), self::ELSEWHERE);
    }

    /**
     * @param  list<string>  $names
     * @return array<string, mixed>
     */
    private static function tree(array $names): array
    {
        $english = require dirname(__DIR__, 2).'/resources/lang/en/feedback-board.php';
        $strings = [];

        foreach ([...self::SHARED, ...$names] as $name) {
            Arr::set($strings, $name, self::translated($name, Arr::get($english, $name)));
        }

        return $strings;
    }

    /**
     * Text by text, so a host's own ones and the fallback language count in each.
     *
     * @param  string|array<string, mixed>  $english
     * @return string|array<string, mixed>
     */
    private static function translated(string $name, string|array $english): string|array
    {
        return is_array($english)
            ? Arr::map($english, fn (string|array $text, string $key) => self::translated("{$name}.{$key}", $text))
            : __("feedback-board::feedback-board.{$name}");
    }
}
