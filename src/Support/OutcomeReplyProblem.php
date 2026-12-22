<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Support;

use RuntimeException;
use YousefAman\FeedbackBoard\Models\{FeedbackItem, FeedbackPreparedReply};

final class OutcomeReplyProblem extends RuntimeException
{
    private function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public static function notOpen(FeedbackItem $item): self
    {
        return new self('not_open', 'Report '.$item->id.' is '.$item->status->value.', so it takes no prepared reply.');
    }

    public static function approvedExists(FeedbackItem $item): self
    {
        return new self('approved_exists', 'Report '.$item->id.' already has an approved reply.');
    }

    public static function notActive(): self
    {
        return new self('not_active', 'This reply is no longer waiting.');
    }

    public static function approverGone(): self
    {
        return new self('approver_gone', 'The person who approved this reply may no longer manage the board.');
    }

    public static function nothingWaiting(FeedbackItem $item): self
    {
        return new self('nothing_waiting', 'Report '.$item->id.' has no prepared reply.');
    }

    public static function onlyDraft(FeedbackItem $item): self
    {
        return new self('only_draft', 'The reply on report '.$item->id.' is a draft; a person has to approve it first.');
    }

    public static function hasImage(): self
    {
        return new self('has_image', 'A reply with an image is approved on the board only.');
    }

    public static function changed(): self
    {
        return new self('changed', 'This reply changed since it was shown. Review it again.');
    }

    // Under the report's lock, after the re-read: a stale fingerprint changes nothing.
    public static function ensureUnchanged(FeedbackPreparedReply $fresh, ?string $expected): void
    {
        if ($expected !== null && ! hash_equals($fresh->fingerprint(), $expected)) {
            throw self::changed();
        }
    }
}
