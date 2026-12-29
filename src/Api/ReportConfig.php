<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Api;

use YousefAman\FeedbackBoard\Enums\FeedbackType;
use YousefAman\FeedbackBoard\FeedbackBoard;
use YousefAman\FeedbackBoard\Services\AttachmentStorage;
use YousefAman\FeedbackBoard\Support\Ui;

final class ReportConfig
{
    private const NS = 'feedback-board::feedback-board.';

    /** @return array<string, mixed>|null */
    public static function build(FeedbackBoard $board): ?array
    {
        $access = Ui::reporterAccess();

        if ($access === null) {
            return null;
        }

        $document = [
            'v' => 1,
            'access' => $access,
            'theme' => Ui::theme(),
            'dir' => __(self::NS.'dir'),
        ];

        if ($access === 'reports') {
            return $document + [
                'urls' => ['my_reports' => Ui::reportsUrl(), 'stylesheet' => Ui::stylesheetUrl()],
                'strings' => ['my_reports' => __(self::NS.'board.my_reports')],
            ];
        }

        $storage = app(AttachmentStorage::class);
        $maxKb = $storage->directLimitKb();
        $extensions = array_values(array_map(
            fn ($mime) => strtolower(trim((string) $mime)),
            (array) config('feedback-board.attachments.allowed_mimes', []),
        ));

        return $document + [
            'urls' => [
                'reports' => route('feedback-board.api.v1.reports.store', ReportPin::query($board->resolveUser()['guard'], app()->getLocale())),
                'my_reports' => Ui::reportsUrl(),
                'stylesheet' => Ui::stylesheetUrl(),
            ],
            'attachments' => ['max_files' => $storage->maxFiles(), 'max_kb' => $maxKb, 'extensions' => $extensions],
            'types' => array_map(fn (FeedbackType $type) => [
                'value' => $type->value,
                'label' => $type->label(),
                'hint' => $type->hint(),
                'icon' => $type->icon(),
            ], FeedbackType::cases()),
            'editor' => EditorConfig::build(),
            'strings' => self::formStrings($storage, $extensions, $maxKb),
        ];
    }

    /**
     * @param  list<string>  $extensions
     * @return array<string, string>
     */
    private static function formStrings(AttachmentStorage $storage, array $extensions, int $maxKb): array
    {
        $form = fn (string $key, array $replace = []) => __(self::NS.'form.'.$key, $replace);
        $size = AttachmentStorage::megabytes($maxKb);

        $strings = [
            'launcher' => __(self::NS.'launcher'),
            'close' => __(self::NS.'close'),
        ];

        foreach ([
            'heading', 'intro', 'type', 'title', 'title_placeholder', 'description', 'description_placeholder',
            'attachments', 'drop', 'browse', 'submit', 'cancel', 'view_reports', 'sent_title', 'sent_ref',
            'sent_body', 'follow', 'send_another',
        ] as $key) {
            $strings[$key] = $form($key);
        }

        return $strings + [
            'attachments_hint' => implode(' · ', [
                $form('paste_hint'),
                $form('attachments_hint', ['types' => implode(', ', array_map('strtoupper', $extensions)), 'size' => $size]),
                $form('max_files', ['count' => $storage->maxFiles()]),
            ]),
            'max_files_reached' => $form('max_files_reached', ['count' => $storage->maxFiles()]),
            'remove_file' => $form('remove_file', ['name' => ':name']),
            'context_note' => $form(
                config('feedback-board.context.enabled', true) && config('feedback-board.context.errors.enabled', false)
                    ? 'context_with_errors' : 'context',
            ),
            'sending' => $form('sending'),
            'error_session' => $form('error_session'),
            'error_rate_limited' => $form('error_rate_limited'),
            'error_generic' => $form('error_generic'),
            'load_failed' => __(self::NS.'screens.load_failed'),
            'uploading_files' => $form('uploading_files', ['current' => ':current', 'total' => ':total', 'percent' => ':percent']),
            'attachments_failed_named' => $form('attachments_failed_named', ['names' => ':names']),
            'file_too_large' => $form('file_too_large', ['size' => $size, 'name' => ':name']),
            'file_type_not_allowed' => $form('file_type_not_allowed', ['name' => ':name']),
            'size_kb' => __(self::NS.'files.kb', ['size' => ':size']),
            'size_mb' => __(self::NS.'files.mb', ['size' => ':size']),
        ];
    }
}
