<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config([
        'services.discord.bot_token' => 'bot-token',
        'services.discord.community_guild_id' => '555',
        'services.discord.api_url' => 'https://discord.test/api',
    ]);
});

function guildMember(string $id, bool $bot = false): array
{
    return ['user' => ['id' => $id, 'bot' => $bot]];
}

test('the members of the pomopensource server are read from Discord, bots left out', function () {
    DB::table('community_members')->insert(['discord_id' => 'left-since']);
    Http::fake(['discord.test/api/v10/guilds/555/members*' => Http::response([guildMember('1'), guildMember('2'), guildMember('3', bot: true)])]);

    $this->artisan('discord:sync-members')->assertSuccessful();

    expect(DB::table('community_members')->orderBy('discord_id')->pluck('discord_id')->all())->toBe(['1', '2']);
    Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bot bot-token')
        && str_contains($request->url(), 'limit=1000') && str_contains($request->url(), 'after=0'));
});

test('servers of more than 1000 are read page by page', function () {
    $first = array_map(fn ($i) => guildMember((string) $i), range(1, 1000));
    Http::fake(['discord.test/api/v10/guilds/555/members*' => Http::sequence()->push($first)->push([guildMember('1001')])]);

    $this->artisan('discord:sync-members')->assertSuccessful();

    expect(DB::table('community_members')->count())->toBe(1001);
    Http::assertSent(fn ($request) => str_contains($request->url(), 'after=1000'));
});

test('a failed read keeps the last list', function () {
    DB::table('community_members')->insert(['discord_id' => '1']);
    Http::fake(['discord.test/*' => Http::response(['message' => 'Missing Access'], 403)]);

    $this->artisan('discord:sync-members')->assertFailed();

    expect(DB::table('community_members')->pluck('discord_id')->all())->toBe(['1']);
});

test('without a bot token nothing is read', function () {
    config(['services.discord.bot_token' => null]);
    Http::fake();

    $this->artisan('discord:sync-members')->assertSuccessful();

    Http::assertNothingSent();
});
