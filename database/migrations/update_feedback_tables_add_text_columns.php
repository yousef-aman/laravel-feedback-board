<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::table('feedback_items', function (Blueprint $t) {
            $t->string('description_format', 16)->nullable();
            $t->timestamp('edited_at')->nullable();
        });

        Schema::table('feedback_comments', function (Blueprint $t) {
            $t->string('body_format', 16)->nullable();
            $t->timestamp('edited_at')->nullable();
        });

        Schema::table('feedback_attachments', function (Blueprint $t) {
            $t->string('inline_key', 32)->nullable();
        });
    }

    public function down(): void {
        $columns = [
            'feedback_items' => ['description_format', 'edited_at'],
            'feedback_comments' => ['body_format', 'edited_at'],
            'feedback_attachments' => ['inline_key'],
        ];

        foreach ($columns as $table => $added) {
            if (Schema::hasColumns($table, $added)) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn($added));
            }
        }
    }
};
