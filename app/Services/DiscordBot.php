<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Calls to Discord as the bot of the pomopensource server. No connection
 * is kept open: the app calls Discord when it needs to.
 */
class DiscordBot
{
    public function configured(): bool
    {
        return (bool) config('services.discord.bot_token');
    }

    /**
     * The Discord IDs of everyone in a server, bots left out. Needs the
     * bot's Server Members Intent.
     *
     * @return list<string>
     */
    public function memberIds(string $guild): array
    {
        $ids = [];
        $after = '0';
        do {
            $page = $this->request()
                ->get($this->url("/guilds/{$guild}/members"), ['limit' => 1000, 'after' => $after])
                ->throw()
                ->json();
            foreach ($page as $member) {
                if (empty($member['user']['bot'])) {
                    $ids[] = (string) $member['user']['id'];
                }
                $after = (string) $member['user']['id'];
            }
        } while (count($page) === 1000);

        return $ids;
    }

    private function request()
    {
        if (! $this->configured()) {
            throw new RuntimeException('DISCORD_BOT_TOKEN is not set.');
        }

        return Http::withHeaders(['Authorization' => 'Bot '.config('services.discord.bot_token')])
            ->acceptJson()
            ->timeout(10);
    }

    private function url(string $path): string
    {
        return config('services.discord.api_url').'/v10'.$path;
    }
}
