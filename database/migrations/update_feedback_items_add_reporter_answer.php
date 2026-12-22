<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::table('feedback_items', function (Blueprint $t) {
            $t->string('reporter_answer', 16)->nullable();
            $t->timestamp('reporter_answered_at')->nullable();
        });
    }

    public function down(): void {
        if (! Schema::hasColumn('feedback_items', 'reporter_answer')) {
            return;
        }

        Schema::table('feedback_items', function (Blueprint $t) {
            $t->dropColumn(['reporter_answer', 'reporter_answered_at']);
        });
    }
};
