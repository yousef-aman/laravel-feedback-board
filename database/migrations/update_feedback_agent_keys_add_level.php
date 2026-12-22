<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::table('feedback_agent_keys', function (Blueprint $t) {
            $t->string('level', 16)->default('notes');
        });
    }

    public function down(): void {
        if (! Schema::hasColumn('feedback_agent_keys', 'level')) {
            return;
        }

        Schema::table('feedback_agent_keys', function (Blueprint $t) {
            $t->dropColumn('level');
        });
    }
};
