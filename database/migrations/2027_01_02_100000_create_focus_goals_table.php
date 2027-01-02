<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Focus goals set with /goal in the pomopensource server: so many
     * minutes over a day or a week from when they were set. One of each
     * per account; a new one replaces it.
     */
    public function up(): void
    {
        Schema::create('focus_goals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('period', 4);
            $table->unsignedInteger('minutes');
            $table->string('label', 100)->nullable();
            // Where the goal was set, and where it is celebrated.
            $table->string('channel_id');
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->timestamp('reached_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'period']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('focus_goals');
    }
};
