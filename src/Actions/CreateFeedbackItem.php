<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Actions;

use Illuminate\Database\Eloquent\Model;
use YousefAman\FeedbackBoard\Support\FeedbackDatabase;
use YousefAman\FeedbackBoard\Enums\{ActivityAction, FeedbackStatus, FeedbackType, TextFormat};
use YousefAman\FeedbackBoard\Events\FeedbackItemCreated;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Support\Utf8;

class CreateFeedbackItem
{
    public function handle(array $data, ?Model $reporter): FeedbackItem
    {
        $type = $data['type'] ?? FeedbackType::Bug;
        if (is_string($type)) {
            $type = FeedbackType::from($type);
        }

        return FeedbackDatabase::transaction(function () use ($data, $reporter, $type) {
            $item = new FeedbackItem([
                'project' => config('feedback-board.project', 'default'),
                'title' => $data['title'],
                ...($data['format'] ?? TextFormat::Plain)->columns('description', $data['description'] ?? null),
                'type' => $type,
                'status' => FeedbackStatus::default(),
                'priority' => $data['priority'] ?? null,
                'meta' => Utf8::cleanAll($data['meta'] ?? []),
            ]);

            if ($reporter) {
                $item->reporter()->associate($reporter);
                $item->reporter_name = $reporter->name ?? null;
                $item->reporter_email = $reporter->email ?? null;
            }
            $item->save();

            $item->activities()->create([
                'actor_type' => $reporter?->getMorphClass(),
                'actor_id' => $reporter?->getKey(),
                'action' => ActivityAction::Created,
                'to_status' => FeedbackStatus::default(),
            ]);

            FeedbackItemCreated::dispatch($item);

            return $item;
        });
    }
}
