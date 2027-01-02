<?php

namespace App\Console\Commands;

use App\Http\Controllers\LeaderboardController;
use App\Models\FocusGoal;
use App\Models\User;
use App\Services\DiscordBot;
use Illuminate\Console\Command;

class WeeklyRecap extends Command
{
    protected $signature = 'discord:weekly-recap {guild? : The server; the pomopensource server by default} {--dry-run : Show the messages, post nothing}';

    protected $description = 'Post the week\'s leaderboard in #weekly-recap, and say so in #general';

    private const TOP = ['🥇', '🥈', '🥉'];

    public function handle(DiscordBot $bot, LeaderboardController $leaderboard): int
    {
        $guild = $this->argument('guild') ?: config('services.discord.community_guild_id');
        if (! $bot->configured() || ! $guild) {
            $this->warn('No bot token or server: nothing to post.');

            return self::SUCCESS;
        }

        // The leaderboard's 7 days, as the Activity shows them.
        $ranked = $leaderboard->ranking($guild, LeaderboardController::PERIODS['week']);
        if ($ranked->isEmpty()) {
            $this->info('Nobody focused this week: nothing to post.');

            return self::SUCCESS;
        }

        $top = $ranked->take(count(self::TOP))->values();
        $ids = User::whereIn('id', $top->pluck('user_id'))->pluck('discord_id', 'id');
        // Whole hours: a server's week is counted in hours.
        $hours = intdiv((int) $ranked->sum('minutes'), 60).'h';
        $leader = "<@{$ids[$top[0]->user_id]}>";

        $lines = [
            '**🍅 Weekly recap** · '.now()->subDays(7)->format('M j').' – '.now()->format('M j'),
            "**{$hours}** focused together by **{$ranked->count()}** ".($ranked->count() === 1 ? 'member' : 'members'),
            '',
            ...$top->map(fn ($row, $i) => self::TOP[$i]." <@{$ids[$row->user_id]}> · ".FocusGoal::duration((int) $row->minutes)),
        ];
        $reached = $this->goalsReached();
        if ($reached) {
            $lines[] = '';
            $lines[] = "🎯 **{$reached}** ".($reached === 1 ? 'member' : 'members').' reached a goal this week. Set yours with `/goal`!';
        }
        $lines[] = '';
        $lines[] = 'See the full leaderboard from the 🏆 in pomopensource.';
        $recap = implode("\n", $lines);

        if ($this->option('dry-run')) {
            $this->line($recap);

            return self::SUCCESS;
        }

        // Nobody is pinged: mentions only show the names.
        $archive = $bot->textChannelNamed($guild, 'weekly-recap');
        $general = $bot->textChannelNamed($guild, 'general');
        if ($archive) {
            $bot->post($archive, $recap);
            if ($general) {
                $bot->post($general, "🏆 This week's recap is out: **{$hours}** focused together, and {$leader} leads with "
                    .FocusGoal::duration((int) $top[0]->minutes)."! See it in <#{$archive}>.");
            }
        } elseif ($general) {
            $bot->post($general, $recap);
        } else {
            $this->error('The server has neither #weekly-recap nor #general.');

            return self::FAILURE;
        }
        $this->info('Recap posted.');

        return self::SUCCESS;
    }

    // Members who reached at least one goal over the week, wherever.
    private function goalsReached(): int
    {
        return FocusGoal::where('reached_at', '>=', now()->subDays(7))->distinct()->count('user_id');
    }
}
