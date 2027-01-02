<?php

use App\Models\ActivityRoom;
use Illuminate\Support\Facades\Schedule;

// Shared Activity timers of calls that ended.
Schedule::command('model:prune', ['--model' => [ActivityRoom::class]])->daily();

// Who is in the pomopensource server, for its leaderboard.
Schedule::command('discord:sync-members')->hourly()
    ->when(fn () => (bool) config('services.discord.bot_token'));
