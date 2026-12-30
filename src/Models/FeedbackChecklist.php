<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use YousefAman\FeedbackBoard\Models\Concerns\UsesFeedbackConnection;

final class FeedbackChecklist extends Model
{
    use UsesFeedbackConnection;

    protected $table = 'feedback_checklists';
    protected $fillable = ['feedback_item_id', 'title'];

    public function tasks(): HasMany { return $this->hasMany(FeedbackTask::class)->orderBy('position')->orderBy('feedback_tasks.id'); }
}
