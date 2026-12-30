<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Support;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\{Blueprint, Builder};
use Illuminate\Support\Facades\{DB, Schema};

final class FeedbackDatabase
{
    public static function connectionName(): ?string
    {
        $connection = config('feedback-board.database.connection');

        if (! is_string($connection)) {
            return null;
        }

        $trimmed = trim($connection);

        return $trimmed !== '' ? $trimmed : null;
    }

    public static function connection(): Connection
    {
        return DB::connection(self::connectionName());
    }

    public static function schema(): Builder
    {
        return Schema::connection(self::connectionName());
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public static function transaction(Closure $callback, int $attempts = 1): mixed
    {
        return self::connection()->transaction($callback, $attempts);
    }

    public static function afterCommit(Closure $callback): void
    {
        self::connection()->afterCommit($callback);
    }

    /**
     * Configured polymorphic key type (`uuid`, `ulid`, or `int`), falling back
     * to Laravel's global `Builder::$defaultMorphKeyType`.
     */
    public static function morphKeyType(): string
    {
        $configured = config('feedback-board.database.morph_key_type');

        if (is_string($configured)) {
            $normalized = strtolower(trim($configured));

            if (in_array($normalized, ['uuid', 'ulid', 'int'], true)) {
                return $normalized;
            }
        }

        return Builder::$defaultMorphKeyType;
    }

    public static function morphs(Blueprint $table, string $name, ?string $indexName = null): void
    {
        match (self::morphKeyType()) {
            'uuid' => $table->uuidMorphs($name, $indexName),
            'ulid' => $table->ulidMorphs($name, $indexName),
            default => $table->numericMorphs($name, $indexName),
        };
    }

    public static function nullableMorphs(Blueprint $table, string $name, ?string $indexName = null): void
    {
        match (self::morphKeyType()) {
            'uuid' => $table->nullableUuidMorphs($name, $indexName),
            'ulid' => $table->nullableUlidMorphs($name, $indexName),
            default => $table->nullableNumericMorphs($name, $indexName),
        };
    }

    public static function morphId(Blueprint $table, string $column): void
    {
        match (self::morphKeyType()) {
            'uuid' => $table->uuid($column),
            'ulid' => $table->ulid($column),
            default => $table->unsignedBigInteger($column),
        };
    }
}
