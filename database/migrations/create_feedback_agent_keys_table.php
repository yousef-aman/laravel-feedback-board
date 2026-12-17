<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('feedback_agent_keys', function (Blueprint $t) {
            $t->id();
            $t->morphs('owner');
            $t->string('name', 60);
            $t->char('key_hash', 64)->unique();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamps();
        });
    }
    public function down(): void { Schema::dropIfExists('feedback_agent_keys'); }
};
