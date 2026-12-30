<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Models;

use Illuminate\Database\Eloquent\Model;
use YousefAman\FeedbackBoard\Models\Concerns\UsesFeedbackConnection;

final class FeedbackTask extends Model
{
    use UsesFeedbackConnection;

    protected $table = 'feedback_tasks';
    protected $fillable = ['feedback_checklist_id', 'text', 'done', 'position'];
    protected $casts = ['done' => 'boolean', 'position' => 'integer'];
}
