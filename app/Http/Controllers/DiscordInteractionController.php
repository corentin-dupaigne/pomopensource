<?php

namespace App\Http\Controllers;

use App\Models\FocusGoal;
use App\Models\User;
use App\Services\DiscordBot;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The slash commands of the pomopensource server's bot. Discord sends each
 * one here, signed, and shows the answer: no bot stays connected.
 */
class DiscordInteractionController extends Controller
{
    public function __construct(private DiscordBot $bot) {}

    private const PING = 1;

    private const COMMAND = 2;

    private const PONG = 1;

    private const MESSAGE = 4;

    // Seen only by whoever typed the command.
    private const EPHEMERAL = 64;

    public function handle(Request $request)
    {
        abort_unless($this->signed($request), 401, 'Invalid request signature.');

        $interaction = $request->json()->all();
        if (($interaction['type'] ?? null) === self::PING) {
            return response()->json(['type' => self::PONG]);
        }
        $command = $interaction['data']['name'] ?? null;
        abort_unless(($interaction['type'] ?? null) === self::COMMAND && in_array($command, ['goal', 'status'], true), 400);

        $discordId = (string) ($interaction['member']['user']['id'] ?? $interaction['user']['id'] ?? '');
        $user = $discordId ? User::where('discord_id', $discordId)->first() : null;
        if (! $user) {
            return $this->reply("Your focus time isn't on pomopensource yet. Join a voice channel, click 🚀 **Activities** and pick **pomopensource**, then set your goal again.", private: true);
        }

        if ($command === 'status') {
            return $this->reply($this->status($user), private: true);
        }

        $options = collect($interaction['data']['options'] ?? [])->pluck('value', 'name');
        if (! $options->has('hours') || ! in_array($options->get('period'), ['day', 'week'], true)) {
            return $this->reply('Say how many hours, and for when: `/goal hours:4 period:today`.', private: true);
        }

        $period = $options->get('period');
        $minutes = (int) round($options->get('hours') * 60);
        $max = FocusGoal::PERIODS[$period] * 24 * 60;
        if ($minutes < 15 || $minutes > $max) {
            return $this->reply('A goal '.($period === 'week' ? 'for the week' : 'for today').' is between 15min and '.FocusGoal::duration($max).'.', private: true);
        }

        $here = (string) $interaction['channel_id'];
        $shared = $this->goalsChannel($interaction['guild_id'] ?? null) ?? $here;

        // A new goal replaces the one still running, or ends it when it was
        // reached: the weekly recap counts reached goals.
        $running = FocusGoal::where('user_id', $user->id)->where('period', $period)->where('ends_at', '>', now());
        (clone $running)->whereNotNull('reached_at')->update(['ends_at' => now()]);
        $running->whereNull('reached_at')->delete();

        $goal = FocusGoal::create([
            'user_id' => $user->id,
            'period' => $period,
            'minutes' => $minutes,
            'label' => $this->label($options->get('what')),
            'channel_id' => $shared,
            'starts_at' => now(),
            'ends_at' => now()->addDays(FocusGoal::PERIODS[$period]),
            'reached_at' => null,
        ]);
        $announce = "🎯 <@{$discordId}> aims for **".FocusGoal::duration($minutes)."** of focus {$goal->periodText()}{$goal->about()}.";

        if ($shared === $here) {
            return $this->reply($announce);
        }

        // Typed elsewhere: goals are all shared in #goals, where they are
        // celebrated too.
        try {
            $this->bot->post($shared, $announce);
        } catch (Throwable $e) {
            Log::warning('Could not share a goal in #goals', ['error' => $e->getMessage()]);
            $goal->update(['channel_id' => $here]);

            return $this->reply($announce);
        }

        return $this->reply("✅ Goal set! Shared in <#{$shared}>.", private: true);
    }

    /**
     * The server's #goals, found by its name, or null.
     */
    private function goalsChannel(?string $guild): ?string
    {
        if (! $guild || ! $this->bot->configured()) {
            return null;
        }

        return Cache::remember("discord.goals-channel.{$guild}", now()->addHour(), function () use ($guild) {
            try {
                return $this->bot->textChannelNamed($guild, 'goals');
            } catch (Throwable $e) {
                Log::warning('Could not read the server\'s channels', ['error' => $e->getMessage()]);

                return null;
            }
        });
    }

    /**
     * Discord signs the timestamp and the body with the bot's key. An
     * endpoint that accepts unsigned requests is turned off by Discord.
     */
    private function signed(Request $request): bool
    {
        $signature = (string) $request->header('X-Signature-Ed25519');
        $timestamp = (string) $request->header('X-Signature-Timestamp');
        $key = (string) config('services.discord.bot_public_key');
        if (! ctype_xdigit($signature) || strlen($signature) !== 128 || ! ctype_xdigit($key) || strlen($key) !== 64) {
            return false;
        }

        return sodium_crypto_sign_verify_detached(hex2bin($signature), $timestamp.$request->getContent(), hex2bin($key));
    }

    private function status(User $user): string
    {
        $goals = FocusGoal::where('user_id', $user->id)->where('ends_at', '>', now())->orderBy('period')->get();
        if ($goals->isEmpty()) {
            return 'No goal yet. Set one with `/goal hours:4 period:today`, or `/goal hours:20 period:this week`.';
        }

        return $goals->map(function (FocusGoal $goal) {
            $line = ($goal->period === 'week' ? 'This week' : 'Today').$goal->about().': **'
                .FocusGoal::duration(min($goal->progress(), $goal->minutes)).'** of '.FocusGoal::duration($goal->minutes);

            return $goal->reached_at ? "{$line} ✅" : "{$line}, ends <t:{$goal->ends_at->timestamp}:R>";
        })->implode("\n");
    }

    // One line, shown in bold: no Discord formatting of its own.
    private function label(?string $what): ?string
    {
        $what = str_replace(['*', '_', '~', '`', '|', '>', '#', '<', '@'], '', (string) $what);
        $what = mb_substr(trim(preg_replace('/\s+/', ' ', $what)), 0, 80);

        return $what === '' ? null : $what;
    }

    private function reply(string $content, bool $private = false)
    {
        return response()->json(['type' => self::MESSAGE, 'data' => [
            'content' => $content,
            'allowed_mentions' => ['parse' => []],
            'flags' => $private ? self::EPHEMERAL : 0,
        ]]);
    }
}
