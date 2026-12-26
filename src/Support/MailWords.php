<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\AnonymousNotifiable;
use YousefAman\FeedbackBoard\Models\FeedbackItem;

/** The texts of a notification about a report. Each of them can use every placeholder of values(). */
final class MailWords
{
    public function __construct(private readonly FeedbackItem $item, private readonly ?object $recipient = null) {}

    /** @param  array<string, string>  $more */
    public function plain(string $name, array $more = []): string
    {
        return __('feedback-board::feedback-board.mail.'.$name, $more + $this->values());
    }

    /**
     * For a line of an e-mail, which is Markdown.
     *
     * @param  array<string, string>  $more
     */
    public function markdown(string $name, array $more = []): string
    {
        return __('feedback-board::feedback-board.mail.'.$name, array_map(MailText::escape(...), $more + $this->values()));
    }

    /** For the title of a bell entry. */
    public function html(string $name): string
    {
        return __('feedback-board::feedback-board.mail.'.$name, array_map(e(...), $this->values()));
    }

    /** The recipient's name, else their e-mail address, else empty. */
    public function recipient(): string
    {
        $name = match (true) {
            $this->recipient instanceof Model => Person::name($this->recipient),
            $this->recipient instanceof AnonymousNotifiable => $this->recipient->routeNotificationFor('mail'),
            default => null,
        };

        return is_string($name) ? $name : '';
    }

    /** @return array<string, string> */
    private function values(): array
    {
        return [
            'id' => (string) $this->item->id,
            'title' => (string) $this->item->title,
            'type' => (string) $this->item->type?->label(),
            'status' => (string) $this->item->status?->label(),
            'reporter' => (string) $this->item->reporterLabel(),
            'name' => $this->recipient(),
            'app' => (string) config('app.name'),
        ];
    }
}
