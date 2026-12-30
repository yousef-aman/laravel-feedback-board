<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use YousefAman\FeedbackBoard\Support\FeedbackDatabase;

return new class extends Migration {
    public function getConnection(): ?string
    {
        return FeedbackDatabase::connectionName();
    }

    public function up(): void {
        FeedbackDatabase::schema()->table('feedback_items', function (Blueprint $t) {
            $t->string('description_format', 16)->nullable();
            $t->timestamp('edited_at')->nullable();
        });

        FeedbackDatabase::schema()->table('feedback_comments', function (Blueprint $t) {
            $t->string('body_format', 16)->nullable();
            $t->timestamp('edited_at')->nullable();
        });

        FeedbackDatabase::schema()->table('feedback_attachments', function (Blueprint $t) {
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
            if (FeedbackDatabase::schema()->hasColumns($table, $added)) {
                FeedbackDatabase::schema()->table($table, fn (Blueprint $t) => $t->dropColumn($added));
            }
        }
    }
};
