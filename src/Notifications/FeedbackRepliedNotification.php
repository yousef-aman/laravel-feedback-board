<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use YousefAman\FeedbackBoard\Models\FeedbackComment;
use YousefAman\FeedbackBoard\Support\{MailLayout, MailWords};

class FeedbackRepliedNotification extends Notification
{
    use Queueable;

    public function __construct(public FeedbackComment $comment) {}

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
        return MailLayout::report('reply', $this->comment->item, 'reporter', $notifiable, (string) $this->comment->body);
    }

    public function toArray(object $notifiable): array
    {
        $item = $this->comment->item;

        // Filament renders a notification title as (sanitized) HTML: the reporter's title must be text.
        return MailLayout::database(
            (new MailWords($item, $notifiable))->html('reply_subject'),
            $item,
            'reporter',
            ['feedback_item_id' => $item->id, 'kind' => 'reply'],
            $notifiable,
        );
    }
}
