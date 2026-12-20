<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\{BelongsTo, MorphTo};
use YousefAman\FeedbackBoard\Enums\{FeedbackStatus, PreparedReplyState};

class FeedbackPreparedReply extends Model
{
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

    public function returnToDraft(): void
    {
        $this->forceFill([
            'state' => PreparedReplyState::Draft,
            'approved_by_type' => null,
            'approved_by_id' => null,
            'approved_via' => null,
            'approved_at' => null,
        ])->save();
    }

    public static function returnKeyApprovalsToDraft(int $keyId): int
    {
        $count = 0;
        foreach (self::active()->where('agent_key_id', $keyId)->where('approved_via', 'terminal')->get() as $reply) {
            $reply->returnToDraft();
            $count++;
        }

        return $count;
    }
}
