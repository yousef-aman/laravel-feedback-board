<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Models;

use Illuminate\Database\Eloquent\Model;
use YousefAman\FeedbackBoard\Enums\LabelColor;
use YousefAman\FeedbackBoard\Models\Concerns\UsesFeedbackConnection;

/** One list for the whole board. */
final class FeedbackLabel extends Model
{
    use UsesFeedbackConnection;

    protected $table = 'feedback_labels';
    protected $fillable = ['name', 'color'];
    protected $casts = ['color' => LabelColor::class];
}
