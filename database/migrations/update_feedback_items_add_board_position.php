<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::table('feedback_items', function (Blueprint $t) {
            $t->bigInteger('board_position')->nullable();
        });
    }

    public function down(): void {
        if (! Schema::hasColumn('feedback_items', 'board_position')) {
            return;
        }

        Schema::table('feedback_items', function (Blueprint $t) {
            $t->dropColumn('board_position');
        });
    }
};
