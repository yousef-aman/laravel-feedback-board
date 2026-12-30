<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use YousefAman\FeedbackBoard\Support\FeedbackDatabase;

return new class extends Migration {
    private const COLUMNS = [
        ['feedback_attachments', 'feedback_item_id'],
        ['feedback_attachments', 'feedback_comment_id'],
        ['feedback_activities', 'feedback_item_id'],
        ['feedback_reads', 'feedback_item_id'],
    ];

    public function getConnection(): ?string
    {
        return FeedbackDatabase::connectionName();
    }

    public function up(): void {
        foreach (self::COLUMNS as [$table, $column]) {
            // MySQL and MariaDB index a foreign key by themselves.
            if (! FeedbackDatabase::schema()->hasIndex($table, [$column])) {
                FeedbackDatabase::schema()->table($table, fn (Blueprint $t) => $t->index($column, self::index($table, $column)));
            }
        }
    }

    public function down(): void {
        foreach (self::COLUMNS as [$table, $column]) {
            if (FeedbackDatabase::schema()->hasIndex($table, self::index($table, $column))) {
                FeedbackDatabase::schema()->table($table, fn (Blueprint $t) => $t->dropIndex(self::index($table, $column)));
            }
        }
    }

    private static function index(string $table, string $column): string {
        return "{$table}_{$column}_index";
    }
};
