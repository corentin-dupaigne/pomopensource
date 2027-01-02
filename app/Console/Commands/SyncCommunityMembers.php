<?php

namespace App\Console\Commands;

use App\Services\DiscordBot;
use Illuminate\Console\Command;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;

class SyncCommunityMembers extends Command
{
    protected $signature = 'discord:sync-members';

    protected $description = 'Read who is in the pomopensource server, for its leaderboard';

    public function handle(DiscordBot $bot): int
    {
        $guild = config('services.discord.community_guild_id');
        if (! $bot->configured() || ! $guild) {
            $this->warn('No bot token or community server: nothing to read.');

            return self::SUCCESS;
        }

        // A failed read keeps the last list rather than emptying it.
        try {
            $ids = $bot->memberIds($guild);
        } catch (RequestException $e) {
            $this->error('Discord refused the members list: '.$e->response->status());

            return self::FAILURE;
        }

        DB::transaction(function () use ($ids) {
            DB::table('community_members')->delete();
            foreach (array_chunk($ids, 500) as $chunk) {
                DB::table('community_members')->insert(array_map(fn ($id) => ['discord_id' => $id], $chunk));
            }
        });
        $this->info(count($ids).' members.');

        return self::SUCCESS;
    }
}
