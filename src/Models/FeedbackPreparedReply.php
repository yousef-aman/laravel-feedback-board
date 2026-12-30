<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Models;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\{BelongsTo, MorphTo};
use YousefAman\FeedbackBoard\Enums\{FeedbackStatus, PreparedReplyState};
use YousefAman\FeedbackBoard\Models\Concerns\UsesFeedbackConnection;
use YousefAman\FeedbackBoard\Support\OutcomeReplyLock;

class FeedbackPreparedReply extends Model
{
    use UsesFeedbackConnection;

    protected $table = 'feedback_prepared_replies';
    protected $guarded = [];
    protected $casts = [
        'state' => PreparedReplyState::class,
        'outcome' => FeedbackStatus::class,
        'approved_at' => 'datetime',
        'sent_at' => 'datetime',
        'upload_expires_at' => 'datetime',
    ];

    public function item(): BelongsTo { return $this->belongsTo(FeedbackItem::class, 'feedback_item_id'); }
    public function comment(): BelongsTo { return $this->belongsTo(FeedbackComment::class, 'feedback_comment_id'); }
    public function preparedBy(): MorphTo { return $this->morphTo(); }
    public function approvedBy(): MorphTo { return $this->morphTo(); }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('state', [PreparedReplyState::Draft->value, PreparedReplyState::Approved->value]);
    }

    public function hasImage(): bool
    {
        return $this->image_path !== null;
    }

    // Not updated_at: its one-second resolution misses a change made within the same second.
    public function fingerprint(): string
    {
        return hash('sha256', json_encode([
            (string) $this->getKey(),
            $this->state?->value,
            $this->outcome?->value,
            (string) $this->body,
            $this->image_path,
            $this->approved_by_type,
            $this->approved_by_id === null ? null : (string) $this->approved_by_id,
        ], JSON_THROW_ON_ERROR));
    }

    public function returnToDraft(): void
    {
        OutcomeReplyLock::run((int) $this->feedback_item_id, function (): void {
            $this->refresh();
            if ($this->state->isActive()) {
                $this->resetToDraft();
            }
        });
    }

    public static function returnKeyApprovalsToDraft(int $keyId): int
    {
        $ids = self::active()->where('agent_key_id', $keyId)->where('approved_via', 'terminal')->pluck('id');
        $count = 0;

        foreach ($ids as $id) {
            try {
                $count += (int) OutcomeReplyLock::run((int) self::whereKey($id)->value('feedback_item_id'), function () use ($id): bool {
                    $reply = self::find($id);
                    if ($reply === null || ! $reply->state->isActive() || $reply->approved_via !== 'terminal') {
                        return false;
                    }
                    $reply->resetToDraft();

                    return true;
                });
            } catch (LockTimeoutException $e) {
                report($e);
            }
        }

        return $count;
    }

    public function resetToDraft(): void
    {
        $this->updateWaiting([
            'state' => PreparedReplyState::Draft,
            'approved_by_type' => null,
            'approved_by_id' => null,
            'approved_via' => null,
            'approved_at' => null,
        ]);
    }

    // A move that is still being saved may have discarded this reply already: the database compares the state as it writes.
    public function updateWaiting(array $columns): bool
    {
        self::active()->whereKey($this->getKey())->update($columns);

        return $this->refresh()->state->isActive();
    }
}
