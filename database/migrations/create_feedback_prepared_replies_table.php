<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('feedback_prepared_replies', function (Blueprint $t) {
            // Every index is named: with a table prefix, the default names pass MySQL's 64 character limit.
            $t->id();
            $t->foreignId('feedback_item_id')->constrained('feedback_items', indexName: 'feedback_prepared_replies_item_foreign')->cascadeOnDelete();
            $t->string('outcome', 16);
            $t->text('body');
            $t->string('state', 16);
            $t->string('commit_sha', 64)->nullable();
            $t->unsignedBigInteger('agent_key_id')->nullable();
            $t->string('agent_key_name', 60);
            $t->morphs('prepared_by', 'feedback_prepared_replies_prepared_by_index');
            $t->nullableMorphs('approved_by', 'feedback_prepared_replies_approved_by_index');
            $t->string('approved_via', 16)->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->string('sent_via', 16)->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->unsignedBigInteger('feedback_comment_id')->nullable();
            $t->string('image_disk')->nullable();
            $t->string('image_path')->nullable();
            $t->string('image_name')->nullable();
            $t->string('image_mime')->nullable();
            $t->unsignedInteger('image_size')->nullable();
            $t->char('upload_token_hash', 64)->nullable();
            $t->timestamp('upload_expires_at')->nullable();
            $t->timestamps();

            $t->index(['feedback_item_id', 'state'], 'feedback_prepared_replies_item_state_index');
        });
    }

    public function down(): void { Schema::dropIfExists('feedback_prepared_replies'); }
};
