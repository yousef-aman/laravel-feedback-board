<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use YousefAman\FeedbackBoard\Models\{FeedbackComment, FeedbackItem};
use YousefAman\FeedbackBoard\Support\{MailLayout, MailText};

/** Tells developers that a resolved report is back in review, with the reporter's note when there is one. */
class ReporterReopenedNotification extends Notification
{
    use Queueable;

    public function __construct(public FeedbackItem $item, public ?FeedbackComment $note = null) {}

    public function via(object $notifiable): array
    {
        $channels = config('feedback-board.notifications.channels', ['mail']);
        // on-demand (email-only) recipients can't receive the database channel
        return $notifiable instanceof \Illuminate\Notifications\AnonymousNotifiable
            ? array_values(array_diff($channels, ['database']))
            : $channels;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = MailLayout::message($this->item, 'developer', $notifiable)
            ->subject(__('feedback-board::feedback-board.mail.reopened_subject', ['title' => $this->item->title]))
            ->line(__('feedback-board::feedback-board.mail.reopened_line', ['id' => $this->item->id]));

        return $this->note === null ? $mail : $mail->line(MailText::line((string) $this->note->body));
    }

    public function toArray(object $notifiable): array
    {
        // Filament renders a notification title as (sanitized) HTML: the reporter's title must be text.
        return MailLayout::database(
            __('feedback-board::feedback-board.mail.reopened_subject', ['title' => e($this->item->title)]),
            $this->item,
            'developer',
            ['feedback_item_id' => $this->item->id, 'kind' => 'reporter_reopened'] + ($this->note === null ? [] : ['feedback_comment_id' => $this->note->id, 'reply' => (string) $this->note->body]),
            $notifiable,
        );
    }
}
