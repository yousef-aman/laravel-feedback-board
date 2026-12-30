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
            $t->string('reporter_answer', 16)->nullable();
            $t->timestamp('reporter_answered_at')->nullable();
        });
    }

    public function down(): void {
        if (! FeedbackDatabase::schema()->hasColumn('feedback_items', 'reporter_answer')) {
            return;
        }

        FeedbackDatabase::schema()->table('feedback_items', function (Blueprint $t) {
            $t->dropColumn(['reporter_answer', 'reporter_answered_at']);
        });
    }
};
