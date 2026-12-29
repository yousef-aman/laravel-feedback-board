<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Models;

use Illuminate\Database\Eloquent\Model;

final class FeedbackTask extends Model
{
    protected $table = 'feedback_tasks';
    protected $fillable = ['feedback_checklist_id', 'text', 'done', 'position'];
    protected $casts = ['done' => 'boolean', 'position' => 'integer'];
}
