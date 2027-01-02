<?php

use App\Models\FocusedSession;
use App\Models\FocusGoal;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserSetting;
use Carbon\Carbon;
use Database\Seeders\SettingsSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

const RECAP_GUILD = '555';
const RECAP_ARCHIVE = '800000000000000001';
const RECAP_GENERAL = '800000000000000002';

beforeEach(function () {
    $this->seed(SettingsSeeder::class);
    config([
        'services.discord.bot_token' => 'bot-token',
        'services.discord.community_guild_id' => RECAP_GUILD,
        'services.discord.api_url' => 'https://discord.test/api',
    ]);
    $this->travelTo(Carbon::parse('2027-01-10 14:30:00'));
});

function recapMember(string $discordId, int $minutes, bool $inServer = true): User
{
    $user = User::factory()->create(['discord_id' => $discordId]);
    if ($inServer) {
        DB::table('community_members')->insert(['discord_id' => $discordId]);
    }
    FocusedSession::create(['user_id' => $user->id, 'started_at' => now()->subDay(), 'minute_focused' => $minutes]);

    return $user;
}

function recapServer(bool $archive = true, bool $general = true, bool $emoji = false): void
{
    $channels = [['id' => '800000000000000009', 'type' => 2, 'name' => 'weekly-recap']];
    if ($archive) {
        $channels[] = ['id' => RECAP_ARCHIVE, 'type' => 0, 'name' => $emoji ? '🏆・weekly-recap' : 'weekly-recap'];
    }
    if ($general) {
        $channels[] = ['id' => RECAP_GENERAL, 'type' => 0, 'name' => $emoji ? '💬・general' : 'general'];
    }
    Http::fake([
        'discord.test/api/v10/guilds/'.RECAP_GUILD.'/channels' => Http::response($channels),
        'discord.test/api/v10/channels/*/messages' => Http::response(['id' => '1']),
    ]);
}

function posted(string $channel): array
{
    return Http::recorded()
        ->filter(fn ($pair) => $pair[0]->url() === "https://discord.test/api/v10/channels/{$channel}/messages")
        ->map(fn ($pair) => $pair[0]['content'])
        ->values()->all();
}

test('the week\'s leaderboard is posted in #weekly-recap, and #general is told', function () {
    recapServer();
    recapMember('11', 24 * 60 + 10);
    recapMember('22', 600);
    recapMember('33', 300);
    recapMember('44', 100);
    $goal = recapMember('55', 20);
    FocusGoal::create(['user_id' => $goal->id, 'period' => 'day', 'minutes' => 15, 'channel_id' => '1',
        'starts_at' => now()->subDays(2), 'ends_at' => now()->subDay(), 'reached_at' => now()->subDays(2)]);

    $this->artisan('discord:weekly-recap')->assertSuccessful();

    // 12h a day at most: 24h10 in one day counts 12h.
    expect(posted(RECAP_ARCHIVE))->toBe([implode("\n", [
        '**🍅 Weekly recap** · Jan 3 – Jan 10',
        '**29h** focused together by **5** members',
        '',
        '🥇 <@11> · 12h',
        '🥈 <@22> · 10h',
        '🥉 <@33> · 5h',
        '',
        '🎯 **1** member reached a goal this week. Set yours with `/goal`!',
        '',
        'See the full leaderboard from the 🏆 in pomopensource.',
    ])])->and(posted(RECAP_GENERAL))->toBe([
        "🏆 This week's recap is out: **29h** focused together, and <@11> leads with 12h! See it in <#".RECAP_ARCHIVE.'>.',
    ]);
    Http::assertSent(fn ($request) => $request->method() !== 'POST'
        || $request['allowed_mentions'] === ['parse' => [], 'users' => []]);
});

test('it follows the leaderboard: not other servers\' members, nor those who chose not to appear', function () {
    recapServer();
    recapMember('11', 60);
    recapMember('22', 600, inServer: false);
    $hidden = recapMember('33', 600);
    UserSetting::create(['user_id' => $hidden->id, 'setting_id' => Setting::where('key', 'show_in_leaderboards')->value('id'), 'value' => '0']);
    FocusedSession::create(['user_id' => User::where('discord_id', '11')->value('id'), 'started_at' => now()->subDays(8), 'minute_focused' => 600]);

    $this->artisan('discord:weekly-recap')->assertSuccessful();

    expect(posted(RECAP_ARCHIVE)[0])->toContain('**1h** focused together by **1** member')
        ->toContain('🥇 <@11> · 1h')
        ->not->toContain('🥈')
        ->not->toContain('🎯');
});

test('without #weekly-recap, the recap goes in #general', function () {
    recapServer(archive: false);
    recapMember('11', 60);

    $this->artisan('discord:weekly-recap')->assertSuccessful();

    expect(posted(RECAP_GENERAL))->toHaveCount(1)
        ->and(posted(RECAP_GENERAL)[0])->toStartWith('**🍅 Weekly recap**');
});

test('channels named with an emoji are found', function () {
    recapServer(emoji: true);
    recapMember('11', 60);

    $this->artisan('discord:weekly-recap')->assertSuccessful();

    expect(posted(RECAP_ARCHIVE))->toHaveCount(1)
        ->and(posted(RECAP_GENERAL))->toHaveCount(1);
});

test('a dry run shows the recap and posts nothing', function () {
    recapServer();
    recapMember('11', 60);

    $this->artisan('discord:weekly-recap --dry-run')
        ->expectsOutputToContain('🥇 <@11> · 1h')
        ->assertSuccessful();

    Http::assertNothingSent();
});

test('a week nobody focused posts nothing', function () {
    recapServer();

    $this->artisan('discord:weekly-recap')->assertSuccessful();

    Http::assertNothingSent();
});

test('it runs on Sunday at 14:30 UTC', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains($event->command, 'discord:weekly-recap'));

    expect($event->expression)->toBe('30 14 * * 0')
        ->and($event->timezone)->toBe('UTC');
});
