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
            $t->timestamp('reporter_read_at')->nullable();
            $t->timestamp('reporter_activity_at')->nullable();
        });

        // No reply sent before the upgrade turns unread, and each reporter's list keeps its order.
        $connection = FeedbackDatabase::connection();
        $connection->table('feedback_items')->update([
            'reporter_read_at' => now(),
            'reporter_activity_at' => $connection->raw($connection->getQueryGrammar()->wrap('updated_at')),
        ]);

        FeedbackDatabase::schema()->table('feedback_comments', function (Blueprint $t) {
            $t->index(['feedback_item_id', 'is_internal', 'created_at'], 'feedback_comments_unread_index');
        });
    }

    public function down(): void {
        // MySQL backs the feedback_item_id foreign key with the composite index that leads with it, and refuses
        // to drop that index (error 1553) unless another one covers the column first.
        // The index stays after the rollback, so a later up() and down() find it already there.
        if (! FeedbackDatabase::schema()->hasIndex('feedback_comments', ['feedback_item_id'])) {
            FeedbackDatabase::schema()->table('feedback_comments', function (Blueprint $t) {
                $t->index('feedback_item_id');
            });
        }

        FeedbackDatabase::schema()->table('feedback_comments', function (Blueprint $t) {
            $t->dropIndex('feedback_comments_unread_index');
        });

        FeedbackDatabase::schema()->table('feedback_items', function (Blueprint $t) {
            $t->dropColumn(['reporter_read_at', 'reporter_activity_at']);
        });
    }
};
