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
        FeedbackDatabase::schema()->create('feedback_comments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('feedback_item_id')->constrained('feedback_items')->cascadeOnDelete();
            FeedbackDatabase::nullableMorphs($t, 'author');
            $t->string('author_role')->default('developer');
            $t->text('body');
            $t->boolean('is_internal')->default(false)->index();
            $t->timestamps();
        });
    }
    public function down(): void { FeedbackDatabase::schema()->dropIfExists('feedback_comments'); }
};
