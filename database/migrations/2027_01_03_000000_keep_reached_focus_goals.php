<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Reached goals are kept once replaced, for the weekly recap: an
     * account has many goals of a period, one of them running.
     */
    public function up(): void
    {
        Schema::table('focus_goals', function (Blueprint $table) {
            $table->index(['user_id', 'period']);
            $table->dropUnique(['user_id', 'period']);
        });
    }

    public function down(): void
    {
        Schema::table('focus_goals', function (Blueprint $table) {
            $table->unique(['user_id', 'period']);
            $table->dropIndex(['user_id', 'period']);
        });
    }
};
