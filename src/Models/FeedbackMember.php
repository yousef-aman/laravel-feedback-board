<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/** A developer who works on a report besides its assignee. */
final class FeedbackMember extends Model
{
    protected $table = 'feedback_item_members';
    public $timestamps = false;
    protected $fillable = ['feedback_item_id', 'member_type', 'member_id'];

    public function member(): MorphTo { return $this->morphTo(); }
}
