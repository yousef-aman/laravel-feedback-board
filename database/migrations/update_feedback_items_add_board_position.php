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
            $t->bigInteger('board_position')->nullable();
        });
    }

    public function down(): void {
        if (! FeedbackDatabase::schema()->hasColumn('feedback_items', 'board_position')) {
            return;
        }

        FeedbackDatabase::schema()->table('feedback_items', function (Blueprint $t) {
            $t->dropColumn('board_position');
        });
    }
};
