<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use YousefAman\FeedbackBoard\Enums\FeedbackStatus;
use YousefAman\FeedbackBoard\Models\{FeedbackComment, FeedbackItem};
use YousefAman\FeedbackBoard\Support\{MailLayout, MailWords};

/** Tells the reporter that an open report was closed or declined, so ended without a resolution. */
class FeedbackClosedNotification extends Notification
{
    use Queueable;

    /** @param  FeedbackStatus  $status  Closed or Declined */
    public function __construct(public FeedbackItem $item, public FeedbackStatus $status, public ?FeedbackComment $reply = null) {}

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
        return MailLayout::report($this->kind(), $this->item, 'reporter', $notifiable, $this->reply === null ? null : (string) $this->reply->body);
    }

    public function toArray(object $notifiable): array
    {
        return MailLayout::database(
            (new MailWords($this->item, $notifiable))->html($this->kind().'_subject'),
            $this->item,
            'reporter',
            ['feedback_item_id' => $this->item->id, 'kind' => $this->kind()] + ($this->reply === null ? [] : ['feedback_comment_id' => $this->reply->id, 'reply' => (string) $this->reply->body]),
            $notifiable,
        );
    }

    /** 'declined', or 'closed' for any other status. */
    private function kind(): string
    {
        return $this->status === FeedbackStatus::Declined ? 'declined' : 'closed';
    }
}
