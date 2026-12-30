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
        FeedbackDatabase::schema()->create('feedback_agent_keys', function (Blueprint $t) {
            $t->id();
            FeedbackDatabase::morphs($t, 'owner');
            $t->string('name', 60);
            $t->char('key_hash', 64)->unique();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamps();
        });
    }
    public function down(): void { FeedbackDatabase::schema()->dropIfExists('feedback_agent_keys'); }
};
