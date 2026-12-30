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
        FeedbackDatabase::schema()->create('feedback_activities', function (Blueprint $t) {
            $t->id();
            $t->foreignId('feedback_item_id')->constrained('feedback_items')->cascadeOnDelete();
            FeedbackDatabase::nullableMorphs($t, 'actor');
            $t->string('action');
            $t->string('from_status')->nullable();
            $t->string('to_status')->nullable();
            $t->json('properties')->nullable();
            $t->timestamp('created_at')->nullable();
        });
    }
    public function down(): void { FeedbackDatabase::schema()->dropIfExists('feedback_activities'); }
};
