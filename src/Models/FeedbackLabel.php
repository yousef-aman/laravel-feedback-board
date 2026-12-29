<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Models;

use Illuminate\Database\Eloquent\Model;
use YousefAman\FeedbackBoard\Enums\LabelColor;

/** One list for the whole board. */
final class FeedbackLabel extends Model
{
    protected $table = 'feedback_labels';
    protected $fillable = ['name', 'color'];
    protected $casts = ['color' => LabelColor::class];
}
