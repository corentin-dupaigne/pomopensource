<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Who is in the pomopensource server, by Discord ID, as last read from
     * Discord. Its leaderboard counts their focus time wherever it was.
     */
    public function up(): void
    {
        Schema::create('community_members', function (Blueprint $table) {
            $table->string('discord_id')->primary();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('community_members');
    }
};
