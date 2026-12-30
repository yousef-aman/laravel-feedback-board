<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\{BelongsTo, HasMany, MorphTo};
use Illuminate\Support\Collection;
use YousefAman\FeedbackBoard\Database\Factories\FeedbackCommentFactory;
use YousefAman\FeedbackBoard\Enums\{AuthorRole, TextFormat};
use YousefAman\FeedbackBoard\Models\Concerns\UsesFeedbackConnection;
use YousefAman\FeedbackBoard\Support\{InlineImages, StoredFiles};

class FeedbackComment extends Model
{
    use HasFactory;
    use UsesFeedbackConnection;

    protected $fillable = ['feedback_item_id', 'author_type', 'author_id', 'author_role', 'body', 'body_format', 'is_internal'];
    protected $casts = ['author_role' => AuthorRole::class, 'is_internal' => 'bool', 'body_format' => TextFormat::class, 'edited_at' => 'datetime'];

    /** @var list<array{0: string, 1: string}> disk and path of each attachment deleted with this comment */
    protected array $removedFiles = [];

    public function item(): BelongsTo { return $this->belongsTo(FeedbackItem::class, 'feedback_item_id'); }
    public function author(): MorphTo { return $this->morphTo(); }
    public function attachments(): HasMany { return $this->hasMany(FeedbackAttachment::class); }

    /** The AI assistant has always written Markdown. */
    public function bodyFormat(): TextFormat
    {
        return match (true) {
            ($this->getAttributes()['body_format'] ?? null) !== null => $this->body_format,
            $this->author_role === AuthorRole::Ai => TextFormat::Markdown,
            default => TextFormat::Plain,
        };
    }

    public function plainBody(): string
    {
        return $this->bodyFormat()->plain($this->body);
    }

    /** @return Collection<int, FeedbackAttachment> without the images that the text draws itself */
    public function filesBeside(): Collection
    {
        return InlineImages::beside($this->attachments, (string) $this->body, $this->bodyFormat());
    }

    /** With such a file the comment can do without a text. */
    public function hasFilesBesideText(): bool
    {
        $files = $this->attachments();

        return (FeedbackItem::storesFormats() ? $files->whereNull('inline_key') : $files)->exists();
    }

    public function isWrittenBy(mixed $user): bool
    {
        return $user instanceof Model
            && $this->author_type === $user->getMorphClass()
            && (string) $this->author_id === (string) $user->getKey();
    }

    /** @param  FeedbackItem  $item  the comment's report, which the caller has */
    public function isEditableBy(mixed $user, FeedbackItem $item): bool
    {
        return $item->takesEdits() && $this->author_role !== AuthorRole::Ai && $this->isWrittenBy($user);
    }

    protected static function booted(): void
    {
        // The foreign key deletes a comment's attachment rows; only this hook deletes their files.
        static::deleting(function (FeedbackComment $comment) {
            $comment->removedFiles = $comment->attachments()->get(['id', 'disk', 'path'])
                ->map(fn (FeedbackAttachment $attachment) => [$attachment->disk, $attachment->path])
                ->all();

            $comment->attachments()->delete();
        });

        static::deleted(function (FeedbackComment $comment) {
            StoredFiles::deleteAfterCommit($comment->removedFiles);
        });
    }

    protected static function newFactory(): FeedbackCommentFactory { return FeedbackCommentFactory::new(); }
}
