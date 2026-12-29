<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Support;

use Illuminate\Support\Collection;
use YousefAman\FeedbackBoard\Enums\TextFormat;
use YousefAman\FeedbackBoard\Models\FeedbackAttachment;

/** The images inside a text: `![name](image:KEY)`, where KEY is the `inline_key` of a file of that same text. */
final class InlineImages
{
    public const KEY = '[a-z0-9]{8,32}';

    /** For the `key` that comes with a file. */
    public const RULES = ['nullable', 'string', 'regex:/^'.self::KEY.'$/D'];

    /** The key an address names, or null when it is any other address. */
    public static function key(string $address): ?string
    {
        return preg_match('/^image:('.self::KEY.')$/D', $address, $match) === 1 ? $match[1] : null;
    }

    public static function isKey(?string $key): bool
    {
        return preg_match('/^'.self::KEY.'$/D', (string) $key) === 1;
    }

    /** The Markdown with the name of each image in its place, for a reader outside the app. */
    public static function named(string $markdown): string
    {
        return (string) preg_replace('/!\[((?:\\\\.|[^\\\\\]])*)\]\(image:'.self::KEY.'\)/', '$1', $markdown);
    }

    /**
     * @param  iterable<FeedbackAttachment>  $attachments  those of the text itself, never of another one
     * @return array<string, FeedbackAttachment> by key
     */
    public static function of(iterable $attachments): array
    {
        $images = [];
        foreach ($attachments as $attachment) {
            if ($attachment->inline_key !== null && $attachment->isImage()) {
                $images[$attachment->inline_key] ??= $attachment;
            }
        }

        return $images;
    }

    /**
     * The files beside a text: what it draws itself is not shown twice.
     *
     * @param  Collection<int, FeedbackAttachment>  $attachments
     * @return Collection<int, FeedbackAttachment>
     */
    public static function beside(Collection $attachments, string $text, TextFormat $format): Collection
    {
        $drawn = $format === TextFormat::Markdown ? self::mentioned($text) : [];

        return $attachments->reject(fn (FeedbackAttachment $file) => $file->inline_key !== null && in_array($file->inline_key, $drawn, true) && $file->isImage())->values();
    }

    /** @return list<string> every key a text mentions, wherever it stands: a file is only deleted when its key is nowhere */
    public static function mentioned(string $text): array
    {
        preg_match_all('/image:('.self::KEY.')/', $text, $matches);

        return array_values(array_unique($matches[1]));
    }
}
