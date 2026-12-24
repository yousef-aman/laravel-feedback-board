<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private const COLUMNS = [
        ['feedback_attachments', 'feedback_item_id'],
        ['feedback_attachments', 'feedback_comment_id'],
        ['feedback_activities', 'feedback_item_id'],
        ['feedback_reads', 'feedback_item_id'],
    ];

    public function up(): void {
        foreach (self::COLUMNS as [$table, $column]) {
            // MySQL and MariaDB index a foreign key by themselves.
            if (! Schema::hasIndex($table, [$column])) {
                Schema::table($table, fn (Blueprint $t) => $t->index($column, self::index($table, $column)));
            }
        }
    }

    public function down(): void {
        foreach (self::COLUMNS as [$table, $column]) {
            if (Schema::hasIndex($table, self::index($table, $column))) {
                Schema::table($table, fn (Blueprint $t) => $t->dropIndex(self::index($table, $column)));
            }
        }
    }

    private static function index(string $table, string $column): string {
        return "{$table}_{$column}_index";
    }
};
