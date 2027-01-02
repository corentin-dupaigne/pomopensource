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

    /**
     * The ID of a server's text channel by its name, or null. An emoji and
     * a separator before the name are left out: 🎯・goals is goals.
     */
    public function textChannelNamed(string $guild, string $name): ?string
    {
        $channels = collect($this->request()->get($this->url("/guilds/{$guild}/channels"))->throw()->json())
            ->filter(fn ($channel) => ($channel['type'] ?? null) === 0);
        $channel = $channels->first(fn ($channel) => ($channel['name'] ?? null) === $name)
            ?? $channels->first(fn ($channel) => preg_replace('/^[^\p{L}\p{N}]+/u', '', (string) ($channel['name'] ?? '')) === $name);

        return $channel ? (string) $channel['id'] : null;
    }

    /**
     * Post a message, pinging only the users named.
     *
     * @param  list<string>  $mention
     */
    public function post(string $channel, string $content, array $mention = []): void
    {
        $this->request()->post($this->url("/channels/{$channel}/messages"), [
            'content' => $content,
            'allowed_mentions' => ['parse' => [], 'users' => $mention],
        ])->throw();
    }

    /**
     * Set the bot's slash commands in a server: they show up at once.
     *
     * @param  list<array>  $commands
     */
    public function setCommands(string $guild, array $commands): void
    {
        $application = config('services.discord.bot_application_id');
        $this->request()->put($this->url("/applications/{$application}/guilds/{$guild}/commands"), $commands)->throw();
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
