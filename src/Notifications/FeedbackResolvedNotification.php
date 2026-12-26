<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use YousefAman\FeedbackBoard\Models\{FeedbackComment, FeedbackItem};
use YousefAman\FeedbackBoard\Support\{MailLayout, MailWords};

class FeedbackResolvedNotification extends Notification
{
    use Queueable;

    public function __construct(public FeedbackItem $item, public ?FeedbackComment $reply = null) {}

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
        return MailLayout::report('resolved', $this->item, 'reporter', $notifiable, $this->reply === null ? null : (string) $this->reply->body);
    }

    public function toArray(object $notifiable): array
    {
        return MailLayout::database(
            (new MailWords($this->item, $notifiable))->html('resolved_subject'),
            $this->item,
            'reporter',
            ['feedback_item_id' => $this->item->id, 'kind' => 'resolved'] + ($this->reply === null ? [] : ['feedback_comment_id' => $this->reply->id, 'reply' => (string) $this->reply->body]),
            $notifiable,
        );
    }
}
