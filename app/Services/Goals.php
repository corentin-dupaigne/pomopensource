<?php

namespace App\Services;

use App\Models\FocusGoal;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Congratulate, in the channel it was set in, whoever reached their goal.
 */
class Goals
{
    public function __construct(private DiscordBot $bot) {}

    public function check(User $user): void
    {
        $goals = FocusGoal::where('user_id', $user->id)
            ->whereNull('reached_at')
            ->where('ends_at', '>', now())
            ->get();

        foreach ($goals as $goal) {
            if ($goal->progress() < $goal->minutes) {
                continue;
            }
            // Only once, even when two requests check at the same time.
            $claimed = FocusGoal::whereKey($goal->id)->whereNull('reached_at')->update(['reached_at' => now()]);
            if (! $claimed) {
                continue;
            }

            $icon = $goal->period === 'week' ? '🏆' : '🎉';
            $text = "{$icon} <@{$user->discord_id}> reached their ".FocusGoal::duration($goal->minutes)." goal {$goal->periodText()}{$goal->about()}!";
            try {
                $this->bot->post($goal->channel_id, $text, [$user->discord_id]);
            } catch (Throwable $e) {
                Log::warning('Could not post a reached goal', ['goal' => $goal->id, 'error' => $e->getMessage()]);
            }
        }
    }
}
