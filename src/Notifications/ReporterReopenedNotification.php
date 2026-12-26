<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use YousefAman\FeedbackBoard\Models\{FeedbackComment, FeedbackItem};
use YousefAman\FeedbackBoard\Support\{MailLayout, MailWords};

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
        return MailLayout::report('reopened', $this->item, 'developer', $notifiable, $this->note === null ? null : (string) $this->note->body);
    }

    public function toArray(object $notifiable): array
    {
        // Filament renders a notification title as (sanitized) HTML: the reporter's title must be text.
        return MailLayout::database(
            (new MailWords($this->item, $notifiable))->html('reopened_subject'),
            $this->item,
            'developer',
            ['feedback_item_id' => $this->item->id, 'kind' => 'reporter_reopened'] + ($this->note === null ? [] : ['feedback_comment_id' => $this->note->id, 'reply' => (string) $this->note->body]),
            $notifiable,
        );
    }
}
