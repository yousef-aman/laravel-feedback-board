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
        FeedbackDatabase::schema()->create('feedback_attachments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('feedback_item_id')->constrained('feedback_items')->cascadeOnDelete();
            $t->foreignId('feedback_comment_id')->nullable()->constrained('feedback_comments')->cascadeOnDelete();
            $t->string('disk');
            $t->string('path');
            $t->string('original_name');
            $t->string('mime')->nullable();
            $t->unsignedBigInteger('size')->default(0);
            $t->timestamps();
        });
    }
    public function down(): void { FeedbackDatabase::schema()->dropIfExists('feedback_attachments'); }
};
