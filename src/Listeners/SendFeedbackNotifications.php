<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Listeners;

use Closure;
use Illuminate\Events\Dispatcher;
use YousefAman\FeedbackBoard\Support\FeedbackDatabase;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use YousefAman\FeedbackBoard\Enums\{AuthorRole, FeedbackStatus};
use YousefAman\FeedbackBoard\Events\{FeedbackItemCreated, FeedbackReopened, FeedbackReplied, FeedbackStatusChanged};
use YousefAman\FeedbackBoard\Notifications\{FeedbackClosedNotification, FeedbackRepliedNotification, FeedbackResolvedNotification, NewFeedbackNotification, ReporterReopenedNotification, ReporterRepliedNotification};
use YousefAman\FeedbackBoard\Support\DeveloperRecipients;

class SendFeedbackNotifications
{
    public function __construct(protected DeveloperRecipients $recipients) {}

    public function onCreated(FeedbackItemCreated $event): void
    {
        $this->sendAfterCommit(function () use ($event) {
            $this->notifyEach($this->recipients->resolve(), new NewFeedbackNotification($event->item));
        });
    }

    public function onReplied(FeedbackReplied $event): void
    {
        $comment = $event->comment;
        if ($comment->is_internal) {
            return;
        }

        // developer reply -> notify reporter; reporter reply -> notify developers, naming the report
        if ($comment->author_role === AuthorRole::Reporter) {
            if (! $event->notifyDevelopers) {
                return;
            }

            $this->sendAfterCommit(function () use ($comment) {
                $this->notifyEach($this->recipients->resolve(), new ReporterRepliedNotification($comment));
            });

            return;
        }

        if (! $event->notifyReporter) {
            return;
        }

        $this->sendAfterCommit(fn () => $comment->item->reporter?->notify(new FeedbackRepliedNotification($comment)));
    }

    /**
     * The reporter hears about a resolution, and about an open report closed or declined. Filing a
     * finished report away (resolved or declined to closed, and the like) sends nothing.
     */
    public function onStatusChanged(FeedbackStatusChanged $event): void
    {
        $notification = match (true) {
            $event->to === FeedbackStatus::Resolved => new FeedbackResolvedNotification($event->item, $event->reply),
            in_array($event->to, [FeedbackStatus::Closed, FeedbackStatus::Declined], true) && $event->from->isOpen()
                => new FeedbackClosedNotification($event->item, $event->to, $event->reply),
            default => null,
        };

        if ($notification !== null) {
            $this->sendAfterCommit(fn () => $event->item->reporter?->notify($notification));
        }
    }

    public function onReopened(FeedbackReopened $event): void
    {
        $this->sendAfterCommit(function () use ($event) {
            $this->notifyEach($this->recipients->resolve(), new ReporterReopenedNotification($event->item, $event->note));
        });
    }

    public function subscribe(Dispatcher $events): array
    {
        return [
            FeedbackItemCreated::class => 'onCreated',
            FeedbackReplied::class => 'onReplied',
            FeedbackStatusChanged::class => 'onStatusChanged',
            FeedbackReopened::class => 'onReopened',
        ];
    }

    /**
     * Send only once the action's transaction has committed (immediately when there is none),
     * and best-effort: a failure is reported to the host's exception handler, never thrown,
     * so it can neither roll back nor fail the user's report, reply or status change.
     */
    protected function sendAfterCommit(Closure $send): void
    {
        FeedbackDatabase::afterCommit(fn () => rescue($send, report: true));
    }

    /**
     * Send to each recipient on its own, so one failing recipient (a malformed address,
     * a missing notifications table) cannot stop the notification for the others.
     *
     * @param  iterable<object>  $notifiables
     */
    protected function notifyEach(iterable $notifiables, Notification $notification): void
    {
        foreach ($notifiables as $notifiable) {
            rescue(fn () => NotificationFacade::send($notifiable, $notification), report: true);
        }
    }
}
