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
        FeedbackDatabase::schema()->create('feedback_labels', function (Blueprint $t) {
            $t->id();
            $t->string('name', 50);
            $t->string('color', 16);
            $t->timestamps();
        });

        FeedbackDatabase::schema()->create('feedback_item_label', function (Blueprint $t) {
            $t->foreignId('feedback_item_id')->constrained('feedback_items')->cascadeOnDelete();
            $t->foreignId('feedback_label_id')->index()->constrained('feedback_labels')->cascadeOnDelete();
            $t->primary(['feedback_item_id', 'feedback_label_id']);
        });

        FeedbackDatabase::schema()->create('feedback_item_members', function (Blueprint $t) {
            $t->id();
            $t->foreignId('feedback_item_id')->constrained('feedback_items')->cascadeOnDelete();
            $t->string('member_type');
            FeedbackDatabase::morphId($t, 'member_id');
            $t->unique(['feedback_item_id', 'member_type', 'member_id'], 'feedback_item_members_unique');
        });

        FeedbackDatabase::schema()->create('feedback_checklists', function (Blueprint $t) {
            $t->id();
            $t->foreignId('feedback_item_id')->index()->constrained('feedback_items')->cascadeOnDelete();
            $t->string('title', 120);
            $t->timestamps();
        });

        FeedbackDatabase::schema()->create('feedback_tasks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('feedback_checklist_id')->index()->constrained('feedback_checklists')->cascadeOnDelete();
            $t->string('text', 500);
            $t->boolean('done')->default(false);
            $t->unsignedInteger('position');
            $t->timestamps();
        });

        // Last: where this column is, the tables are too.
        FeedbackDatabase::schema()->table('feedback_items', function (Blueprint $t) {
            $t->date('due_on')->nullable();
        });
    }

    public function down(): void {
        if (FeedbackDatabase::schema()->hasColumn('feedback_items', 'due_on')) {
            FeedbackDatabase::schema()->table('feedback_items', fn (Blueprint $t) => $t->dropColumn('due_on'));
        }

        foreach (['feedback_tasks', 'feedback_checklists', 'feedback_item_members', 'feedback_item_label', 'feedback_labels'] as $table) {
            FeedbackDatabase::schema()->dropIfExists($table);
        }
    }
};
