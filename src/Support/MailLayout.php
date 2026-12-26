<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Support;

use YousefAman\FeedbackBoard\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\FeedbackItem;

/**
 * The start of every package e-mail: the package's Markdown template (feedback-board::mail.notification)
 * inside the app's mail layout, the app's mail theme with right-to-left alignment added
 * (feedback-board::mail.theme), and a button that opens the report for the e-mail's audience
 * ('reporter' or 'developer') and recipient, see FeedbackBoard::reportUrl(), when there is a link.
 */
final class MailLayout
{
    public static function message(FeedbackItem $item, string $audience, ?object $recipient = null): ReportMailMessage
    {
        return (new ReportMailMessage(app(FeedbackBoard::class)->reportUrl($item, $audience, $recipient), (new MailWords($item, $recipient))->plain('view_report')))
            ->markdown('feedback-board::mail.notification')
            ->theme('feedback-board::mail.theme');
    }

    /**
     * An e-mail about a report. The texts "{$kind}_subject" and "{$kind}_line" say what happened.
     *
     * @param  string|null  $quote  what someone wrote; empty when they only sent images, null when nobody did
     */
    public static function report(string $kind, FeedbackItem $item, string $audience, ?object $recipient, ?string $quote = null): ReportMailMessage
    {
        $words = new MailWords($item, $recipient);
        $mail = self::message($item, $audience, $recipient)->subject($words->plain($kind.'_subject'));
        $line = $words->markdown($kind.'_line');
        $quote = $quote === null ? null : trim($quote);
        $images = $quote === '' ? $words->markdown('reply_images') : null;
        $ask = $kind === 'resolved' && $mail->actionUrl !== null ? $words->markdown('resolved_ask') : null;

        $mail->lines(array_filter([
            $line,
            $kind === 'new' ? MailText::line((string) $item->title) : null,
            $quote === null || $quote === '' ? $images : MailText::line($quote),
            $ask,
        ], fn (?string $text) => $text !== null));

        return $mail->about(self::data($kind, $item, $audience, $words, [
            'line' => $line,
            'quote' => $quote === null || $quote === '' ? [] : preg_split('/\r\n|\r|\n/', $quote),
            'after' => array_values(array_filter([$images, $ask])),
        ]));
    }

    /**
     * What a template gets as $feedback; the README describes it.
     *
     * @param  array{line: string, before?: list<string>, quote?: list<string>, after?: list<string>}  $texts
     * @return array<string, mixed>
     */
    public static function data(string $kind, FeedbackItem $item, string $audience, MailWords $words, array $texts): array
    {
        return $texts + [
            'kind' => $kind,
            'name' => $words->recipient(),
            'before' => [],
            'quote' => [],
            'after' => [],
            'greeting' => $words->markdown('greeting'),
            'salutation' => $words->markdown('salutation'),
            'link_help' => $words->markdown('link_help', ['action' => $words->plain('view_report')]),
            'report' => [
                'id' => $item->id,
                'title' => (string) $item->title,
                'description' => (string) $item->description,
                'type' => $item->type?->value,
                'type_label' => (string) $item->type?->label(),
                'status' => $item->status?->value,
                'status_label' => (string) $item->status?->label(),
                'color' => $item->status?->color() ?? 'gray',
                'reporter' => $audience === 'developer' ? $item->reporterLabel() : null,
            ],
        ];
    }

    /**
     * A database notification: Filament's bell format, with a button that opens the report, when
     * Filament is installed; otherwise the payload alone. Either way the payload keeps its keys and
     * gains `feedback_url`.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function database(string $title, FeedbackItem $item, string $audience, array $payload, ?object $recipient = null): array
    {
        $url = app(FeedbackBoard::class)->reportUrl($item, $audience, $recipient);
        $payload['feedback_url'] = $url;

        if (! class_exists(\Filament\Notifications\Notification::class)) {
            return $payload;
        }

        // Filament's bell only renders rows carrying format:'filament'; its own keys win over the payload's.
        return \Filament\Notifications\Notification::make()->title($title)->actions(self::bellButton($url))
            ->getDatabaseMessage() + $payload;
    }

    /**
     * The bell entry's "View report" button, marking the entry read; none without a link, or on a
     * Filament older than 4, whose notification actions are another class.
     *
     * @return list<\Filament\Actions\Action>
     */
    public static function bellButton(?string $url): array
    {
        if ($url === null || ! method_exists(\Filament\Actions\Action::class, 'markAsRead')) {
            return [];
        }

        return [
            \Filament\Actions\Action::make('view')
                ->label(__('feedback-board::feedback-board.mail.view_report'))
                ->url($url)
                ->markAsRead(),
        ];
    }
}
