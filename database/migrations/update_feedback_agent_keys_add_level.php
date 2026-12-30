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
        FeedbackDatabase::schema()->table('feedback_agent_keys', function (Blueprint $t) {
            $t->string('level', 16)->default('notes');
        });
    }

    public function down(): void {
        if (! FeedbackDatabase::schema()->hasColumn('feedback_agent_keys', 'level')) {
            return;
        }

        FeedbackDatabase::schema()->table('feedback_agent_keys', function (Blueprint $t) {
            $t->dropColumn('level');
        });
    }
};
