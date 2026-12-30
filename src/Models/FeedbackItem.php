<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\{BelongsToMany, HasMany, HasManyThrough, HasOne, MorphTo};
use YousefAman\FeedbackBoard\Database\Factories\FeedbackItemFactory;
use YousefAman\FeedbackBoard\Enums\{AuthorRole, FeedbackPriority, FeedbackStatus, FeedbackType, ReporterAnswer, TextFormat};
use YousefAman\FeedbackBoard\Models\Concerns\UsesFeedbackConnection;
use YousefAman\FeedbackBoard\Support\{FeedbackDatabase, Images, StoredFiles};

class FeedbackItem extends Model
{
    use HasFactory;
    use UsesFeedbackConnection;

    /** How long after its resolution a report asks its reporter whether the problem is fixed. */
    public const ANSWER_DAYS = 14;

    protected $fillable = [
        'project', 'reporter_type', 'reporter_id', 'reporter_name', 'reporter_email',
        'title', 'description', 'description_format', 'type', 'status', 'priority',
        'assignee_type', 'assignee_id', 'meta', 'resolved_at',
    ];

    protected $casts = [
        'type' => FeedbackType::class,
        'status' => FeedbackStatus::class,
        'priority' => FeedbackPriority::class,
        'meta' => 'array', 'external_refs' => 'array', 'ai_state' => 'array',
        'resolved_at' => 'datetime',
        'reporter_read_at' => 'datetime',
        'reporter_activity_at' => 'datetime',
        'reporter_answer' => ReporterAnswer::class,
        'reporter_answered_at' => 'datetime',
        'description_format' => TextFormat::class,
        'edited_at' => 'datetime',
    ];

    /** @var list<array{0: string|null, 1: string|null}> disk and path of each file deleted with this report */
    protected array $removedFiles = [];

    public function reporter(): MorphTo { return $this->morphTo(); }
    public function assignee(): MorphTo { return $this->morphTo(); }
    public function comments(): HasMany { return $this->hasMany(FeedbackComment::class); }
    public function attachments(): HasMany { return $this->hasMany(FeedbackAttachment::class); }
    public function preparedReplies(): HasMany { return $this->hasMany(FeedbackPreparedReply::class); }
    public function preparedReply(): HasOne { return $this->hasOne(FeedbackPreparedReply::class)->active()->latestOfMany(); }
    public function activities(): HasMany { return $this->hasMany(FeedbackActivity::class)->latest('created_at'); }
    public function labels(): BelongsToMany { return $this->belongsToMany(FeedbackLabel::class, 'feedback_item_label')->orderBy('feedback_labels.id'); }
    public function members(): HasMany { return $this->hasMany(FeedbackMember::class)->orderBy('id'); }
    public function checklists(): HasMany { return $this->hasMany(FeedbackChecklist::class)->orderBy('id'); }
    public function tasks(): HasManyThrough { return $this->hasManyThrough(FeedbackTask::class, FeedbackChecklist::class); }

    public function context(): ?array
    {
        $context = $this->meta['context'] ?? null;

        return is_array($context) ? $context : null;
    }

    /** The report's first own allow-listed image (never a comment's): the Kanban cover. */
    public function coverAttachment(): HasOne
    {
        return $this->hasOne(FeedbackAttachment::class)->ofMany(['id' => 'min'], function (Builder $query) {
            $query->whereNull('feedback_comment_id')->whereIn('mime', Images::mimes());
        });
    }

    public function scopeOwnedBy(Builder $query, mixed $user): Builder
    {
        if (! $user instanceof Model) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where('reporter_type', $user->getMorphClass())->where('reporter_id', $user->getKey());
    }

    public function scopeWithUnreadCount(Builder $query): Builder
    {
        return $query->withCount(['comments as unread_count' => fn (Builder $comments) => static::unreadComments($comments)]);
    }

    public function scopeHasUnread(Builder $query): Builder
    {
        return $query->whereHas('comments', fn (Builder $comments) => static::unreadComments($comments));
    }

    /** Newest reporter-visible activity first; a NULL falls back to creation on every database. */
    public function scopeLatestForReporter(Builder $query): Builder
    {
        $grammar = $query->getQuery()->getGrammar();
        $table = $this->getTable();

        return $query
            ->orderByRaw('coalesce('.$grammar->wrap($table.'.reporter_activity_at').', '.$grammar->wrap($table.'.created_at').') desc')
            ->orderByDesc($table.'.id');
    }

    public function isReportedBy(mixed $user): bool
    {
        return $user instanceof Model
            && $this->reporter_type === $user->getMorphClass()
            && (string) $this->reporter_id === (string) $user->getKey();
    }

    /** Inside a transaction: locks this report's row and returns it as stored now. */
    public function lockStored(): static
    {
        $row = $this->newQueryWithoutScopes()->whereKey($this->getKey());

        // The write comes first: SQLite waits for another writer only when the transaction has not read yet.
        $row->toBase()->update(['status' => $row->raw($row->getGrammar()->wrap('status'))]);

        return $row->lockForUpdate()->firstOrFail();
    }

    /** Null when the reporter has not answered, and when the app has not run the migration. */
    public function reporterAnswer(): ?ReporterAnswer
    {
        return $this->storesAnswers() ? $this->reporter_answer : null;
    }

    public function asksReporter(mixed $user): bool
    {
        return $this->storesAnswers()
            && $this->reporter_answer === null
            && $this->status === FeedbackStatus::Resolved
            && $this->resolved_at?->gt(now()->subDays(self::ANSWER_DAYS)) === true
            && $this->isReportedBy($user);
    }

    private function storesAnswers(): bool
    {
        return array_key_exists('reporter_answer', $this->getAttributes());
    }

    /** False in an app that has not run the migration: a text is plain there, and stays as it was sent. */
    public static function storesFormats(): bool
    {
        return once(fn () => (new static)->getConnection()->getSchemaBuilder()->hasColumn('feedback_items', 'edited_at'));
    }

    /** Labels, the due date, members and checklists. False in an app that has not run the migration. */
    public static function storesPlans(): bool
    {
        return once(fn () => (new static)->getConnection()->getSchemaBuilder()->hasColumn('feedback_items', 'due_on'));
    }

    /** A day as "2026-06-20", without a time or a time zone. */
    public function dueOn(): ?string
    {
        $day = $this->getAttributes()['due_on'] ?? null;

        // SQLite and SQL Server may give a date with an empty time.
        return $day === null ? null : substr((string) $day, 0, 10);
    }

    /** The day has passed in the app's time zone, and the work has not ended. */
    public function isOverdue(): bool
    {
        return $this->dueOn() !== null && $this->status->isOpen() && $this->dueOn() < today()->toDateString();
    }

    public function descriptionFormat(): TextFormat
    {
        return ($this->getAttributes()['description_format'] ?? null) === null ? TextFormat::Plain : $this->description_format;
    }

    public function plainDescription(): string
    {
        return $this->descriptionFormat()->plain($this->description);
    }

    /** Closed and declined are the end: the words that were decided on stay. */
    public function takesEdits(): bool
    {
        return array_key_exists('edited_at', $this->getAttributes())
            && ! in_array($this->status, [FeedbackStatus::Closed, FeedbackStatus::Declined], true);
    }

    /** The title and the description belong to the reporter, on every screen. */
    public function isEditableBy(mixed $user): bool
    {
        return $this->takesEdits() && $this->isReportedBy($user);
    }

    /** Records that the reporter has seen the replies so far. Leaves updated_at alone. */
    public function markReadBy(mixed $user): bool
    {
        if (! $this->isReportedBy($user)) {
            return false;
        }

        $now = $this->freshTimestamp();
        static::query()->whereKey($this->getKey())->toBase()->update(['reporter_read_at' => $now]);
        $this->forceFill(['reporter_read_at' => $now])->syncOriginalAttribute('reporter_read_at');

        return true;
    }

    /** Replies after this moment are unread: the last read, or the report's creation. */
    public function readMarker(): ?CarbonInterface
    {
        return $this->reporter_read_at ?? $this->created_at;
    }

    /** The "last update" the reporter sees. */
    public function reporterActivity(): ?CarbonInterface
    {
        return $this->reporter_activity_at ?? $this->created_at;
    }

    /** The reporter's name, else e-mail, for display; null when neither is set. */
    public function reporterLabel(): ?string
    {
        foreach ([$this->reporter_name, $this->reporter_email] as $value) {
            if (is_string($value) && trim($value) !== '') {
                return $value;
            }
        }

        return null;
    }

    /**
     * Non-internal comments by anyone but the reporter (developer and AI replies, which also
     * e-mail the reporter), newer than the reporter's last read. Second precision; a reply in
     * the same second as the read is treated as read.
     */
    protected static function unreadComments(Builder $comments): void
    {
        $grammar = $comments->getQuery()->getGrammar();
        $items = (new static)->getTable();
        $table = $comments->getModel()->getTable();

        $comments->where($table.'.is_internal', false)
            ->where($table.'.author_role', '!=', AuthorRole::Reporter->value)
            ->whereRaw(
                $grammar->wrap($table.'.created_at').' > coalesce('
                .$grammar->wrap($items.'.reporter_read_at').', '
                .$grammar->wrap($items.'.created_at').')'
            );
    }

    protected static function booted(): void
    {
        // Covers factories and host code too: the reporter's "last update" starts at creation.
        // Returns nothing: Eloquent fires `creating` through until(), and a returned value would stop
        // every listener registered after this one (host observers, Filament hooks).
        static::creating(function (FeedbackItem $item): void {
            $item->reporter_activity_at ??= $item->freshTimestamp();
        });

        // The foreign keys delete the rows; only these hooks delete the files.
        static::deleting(function (FeedbackItem $item): void {
            $item->removedFiles = $item->attachments()->get(['id', 'disk', 'path'])
                ->map(fn (FeedbackAttachment $file) => [$file->disk, $file->path])->all();

            if (FeedbackDatabase::schema()->hasTable('feedback_prepared_replies')) {
                foreach ($item->preparedReplies()->whereNotNull('image_path')->get(['id', 'image_disk', 'image_path']) as $reply) {
                    $item->removedFiles[] = [$reply->image_disk, $reply->image_path];
                }
            }
        });

        static::deleted(function (FeedbackItem $item): void {
            StoredFiles::deleteAfterCommit($item->removedFiles);
        });
    }

    protected static function newFactory(): FeedbackItemFactory { return FeedbackItemFactory::new(); }
}
