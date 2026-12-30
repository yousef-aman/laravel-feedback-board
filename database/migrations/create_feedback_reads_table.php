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
        FeedbackDatabase::schema()->create('feedback_reads', function (Blueprint $t) {
            $t->id();
            // NULL marks the developer's baseline row: their first board visit.
            $t->foreignId('feedback_item_id')->nullable()->constrained('feedback_items')->cascadeOnDelete();
            // The columns morphs('reader') makes, without its (reader_type, reader_id) index: the
            // unique index below starts with those two columns and serves the same lookups.
            $t->string('reader_type');
            FeedbackDatabase::morphId($t, 'reader_id');
            $t->timestamp('read_at');
            $t->unique(['reader_type', 'reader_id', 'feedback_item_id'], 'feedback_reads_reader_item_unique');
        });
    }
    public function down(): void { FeedbackDatabase::schema()->dropIfExists('feedback_reads'); }
};
