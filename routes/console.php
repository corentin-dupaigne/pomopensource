<?php

use App\Models\ActivityRoom;
use Illuminate\Support\Facades\Schedule;

// Shared Activity timers of calls that ended.
Schedule::command('model:prune', ['--model' => [ActivityRoom::class]])->daily();

// Who is in the pomopensource server, for its leaderboard.
Schedule::command('discord:sync-members')->hourly()
    ->when(fn () => (bool) config('services.discord.bot_token'));

// The week's leaderboard in the pomopensource server, on Sunday evening in
// India and afternoon in Europe, when the week is planned.
Schedule::command('discord:weekly-recap')->weeklyOn(0, '14:30')->timezone('UTC')
    ->when(fn () => (bool) config('services.discord.bot_token'));
