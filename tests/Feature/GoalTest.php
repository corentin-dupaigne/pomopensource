<?php

use App\Models\FocusedSession;
use App\Models\FocusGoal;
use App\Models\User;
use App\Services\Goals;
use Carbon\Carbon;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Http;

const GOAL_CHANNEL = '700000000000000001';

beforeEach(function () {
    $keys = sodium_crypto_sign_keypair();
    $this->secretKey = sodium_crypto_sign_secretkey($keys);
    config([
        'services.discord.bot_public_key' => bin2hex(sodium_crypto_sign_publickey($keys)),
        'services.discord.bot_token' => 'bot-token',
        'services.discord.api_url' => 'https://discord.test/api',
    ]);
    $this->travelTo(Carbon::parse('2027-01-02 09:00:00'));
    $this->user = User::factory()->create(['discord_id' => '4242']);
});

function interact($test, array $interaction, ?string $secretKey = null)
{
    $body = json_encode($interaction);
    $timestamp = (string) now()->timestamp;
    $signature = bin2hex(sodium_crypto_sign_detached($timestamp.$body, $secretKey ?? $test->secretKey));

    return $test->call('POST', '/discord/interactions', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_SIGNATURE_ED25519' => $signature,
        'HTTP_X_SIGNATURE_TIMESTAMP' => $timestamp,
    ], $body);
}

function goal($test, array $options = [], string $discordId = '4242', string $command = 'goal', ?string $guild = null, string $channel = GOAL_CHANNEL)
{
    return interact($test, [
        'type' => 2,
        'guild_id' => $guild,
        'channel_id' => $channel,
        'member' => ['user' => ['id' => $discordId]],
        'data' => ['name' => $command, 'options' => collect($options)->map(fn ($value, $name) => ['name' => $name, 'value' => $value])->values()->all()],
    ]);
}

function status($test)
{
    return goal($test, command: 'status');
}

function focused(User $user, int $minutes, ?Carbon $startedAt = null): FocusedSession
{
    return FocusedSession::create([
        'user_id' => $user->id,
        'started_at' => $startedAt ?? now(),
        'minute_focused' => $minutes,
    ]);
}

test('Discord checks the endpoint with a ping', function () {
    interact($this, ['type' => 1])->assertOk()->assertExactJson(['type' => 1]);
});

test('requests Discord did not sign are refused', function () {
    interact($this, ['type' => 1], sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()))->assertUnauthorized();
    $this->postJson('/discord/interactions', ['type' => 1])->assertUnauthorized();
});

test('a goal for today is announced in the channel', function () {
    $response = goal($this, ['period' => 'day', 'hours' => 4, 'what' => 'Organic chemistry'])->assertOk();

    expect($response->json('type'))->toBe(4)
        ->and($response->json('data.content'))->toBe('🎯 <@4242> aims for **4h** of focus today on **Organic chemistry**.')
        ->and($response->json('data.flags'))->toBe(0)
        ->and($response->json('data.allowed_mentions'))->toBe(['parse' => []]);
    $goal = FocusGoal::sole();
    expect($goal->period)->toBe('day')
        ->and($goal->minutes)->toBe(240)
        ->and($goal->channel_id)->toBe(GOAL_CHANNEL)
        ->and($goal->ends_at->toDateTimeString())->toBe('2027-01-03 09:00:00');
});

test('a goal for the week lasts 7 days, next to the one for today', function () {
    goal($this, ['period' => 'day', 'hours' => 2]);
    $response = goal($this, ['hours' => 20.5, 'period' => 'week']);

    expect($response->json('data.content'))->toBe('🎯 <@4242> aims for **20h30** of focus this week.')
        ->and(FocusGoal::count())->toBe(2)
        ->and(FocusGoal::where('period', 'week')->sole()->ends_at->toDateTimeString())->toBe('2027-01-09 09:00:00');
});

test('a new goal replaces the one of the same period still running', function () {
    goal($this, ['period' => 'day', 'hours' => 2]);
    $this->travel(3)->hours();

    goal($this, ['period' => 'day', 'hours' => 5]);

    $goal = FocusGoal::sole();
    expect($goal->minutes)->toBe(300)
        ->and($goal->starts_at->toDateTimeString())->toBe('2027-01-02 12:00:00');
});

test('a reached goal is kept when a new one starts, and ends then', function () {
    goal($this, ['period' => 'day', 'hours' => 2]);
    FocusGoal::query()->update(['reached_at' => now()]);
    $this->travel(3)->hours();

    goal($this, ['period' => 'day', 'hours' => 5]);

    [$reached, $running] = FocusGoal::orderBy('id')->get();
    expect($reached->minutes)->toBe(120)
        ->and($reached->ends_at->toDateTimeString())->toBe('2027-01-02 12:00:00')
        ->and($running->minutes)->toBe(300)
        ->and($running->reached_at)->toBeNull();
    // Only the running one is shown.
    expect(status($this)->json('data.content'))->toStartWith('Today: **0min** of 5h');
});

test('goals out of range are refused, seen only by their author', function (array $options) {
    $response = goal($this, $options);

    expect($response->json('data.flags'))->toBe(64)
        ->and(FocusGoal::count())->toBe(0);
})->with([
    'more than a day' => [['period' => 'day', 'hours' => 25]],
    'more than a week' => [['hours' => 169, 'period' => 'week']],
    'under 15 minutes' => [['period' => 'day', 'hours' => 0.1]],
]);

test('those who never used pomopensource are told how to start', function () {
    $response = goal($this, ['period' => 'day', 'hours' => 4], discordId: '9999');

    expect($response->json('data.flags'))->toBe(64)
        ->and($response->json('data.content'))->toContain('Activities')
        ->and(FocusGoal::count())->toBe(0);
});

test('what it is about is one plain line', function () {
    goal($this, ['period' => 'day', 'hours' => 1, 'what' => "**bold** @everyone <@1>\n# title"]);

    expect(FocusGoal::sole()->label)->toBe('bold everyone 1 title');
});

test('/status shows the goals so far, privately', function () {
    goal($this, ['period' => 'day', 'hours' => 4, 'what' => 'maths']);
    goal($this, ['hours' => 20, 'period' => 'week']);
    focused($this->user, 70);
    focused($this->user, 50, now()->subDay());

    $response = status($this);

    expect($response->json('data.flags'))->toBe(64)
        ->and($response->json('data.content'))->toBe(
            'Today on **maths**: **1h10** of 4h, ends <t:'.now()->addDay()->timestamp.":R>\n"
            .'This week: **1h10** of 20h, ends <t:'.now()->addWeek()->timestamp.':R>'
        );
});

test('without a goal, /status says how to set one', function () {
    expect(status($this)->json('data.content'))->toStartWith('No goal yet.');
});

test('/goal without hours or period sets nothing', function (array $options) {
    $response = goal($this, $options);

    expect($response->json('data.flags'))->toBe(64)
        ->and(FocusGoal::count())->toBe(0);
})->with([
    'no hours' => [['period' => 'day', 'what' => 'maths']],
    'no period' => [['hours' => 4]],
]);

test('reaching a goal is celebrated once, in its channel, with a mention', function () {
    Http::fake(['discord.test/*' => Http::response(['id' => '1'])]);
    goal($this, ['period' => 'day', 'hours' => 2, 'what' => 'maths']);
    // Before the goal: not counted.
    focused($this->user, 60, now()->subHour());
    $session = focused($this->user, 60);

    app(Goals::class)->check($this->user);
    Http::assertNothingSent();

    $session->update(['minute_focused' => 120]);
    app(Goals::class)->check($this->user);
    app(Goals::class)->check($this->user);

    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request->url() === 'https://discord.test/api/v10/channels/'.GOAL_CHANNEL.'/messages'
        && $request['content'] === '🎉 <@4242> reached their 2h goal today on **maths**!'
        && $request['allowed_mentions'] === ['parse' => [], 'users' => ['4242']]
        && $request->hasHeader('Authorization', 'Bot bot-token'));
    expect(FocusGoal::sole()->reached_at)->not->toBeNull();
});

test('a goal for the week gets a trophy', function () {
    Http::fake(['discord.test/*' => Http::response(['id' => '1'])]);
    goal($this, ['hours' => 1, 'period' => 'week']);
    focused($this->user, 60);

    app(Goals::class)->check($this->user);

    Http::assertSent(fn ($request) => $request['content'] === '🏆 <@4242> reached their 1h goal this week!');
});

test('a goal past its end is not celebrated', function () {
    Http::fake();
    goal($this, ['period' => 'day', 'hours' => 1]);
    $this->travel(25)->hours();
    focused($this->user, 60);

    app(Goals::class)->check($this->user);

    Http::assertNothingSent();
});

test('saving focus time checks the goals', function () {
    Http::fake(['discord.test/*' => Http::response(['id' => '1'])]);
    $this->withoutDefer();
    goal($this, ['period' => 'day', 'hours' => 1]);
    $startedAt = now()->addMinute();
    $this->travelTo($startedAt);
    $this->actingAs($this->user)->postJson('/focused-sessions', ['started_at' => $startedAt->toISOString()])->assertOk();

    $this->actingAs($this->user)->patchJson('/focused-sessions/current', [
        'started_at' => $startedAt->toISOString(),
        'time_focused' => 60 * 60,
        'in_progress' => true,
    ])->assertOk();

    Http::assertSent(fn ($request) => $request['content'] === '🎉 <@4242> reached their 1h goal today!');
});

test('the slash commands are set in the pomopensource server', function () {
    config(['services.discord.community_guild_id' => '555', 'services.discord.bot_application_id' => '777']);
    Http::fake();

    $this->artisan('discord:register-commands')->assertSuccessful();

    Http::assertSent(fn ($request) => $request->method() === 'PUT'
        && $request->url() === 'https://discord.test/api/v10/applications/777/guilds/555/commands'
        && $request[0]['name'] === 'goal' && $request[1]['name'] === 'status');
});

test('Discord needs no CSRF token, which tests never check', function () {
    $route = app('router')->getRoutes()->getByName('discord.interactions');

    expect($route->excludedMiddleware())->toContain(PreventRequestForgery::class);
});

function serverWithGoals(array $channels = [['id' => GOAL_CHANNEL, 'type' => 0, 'name' => 'goals']], int $post = 200): void
{
    Http::fake([
        'discord.test/api/v10/guilds/555/channels' => Http::response(array_merge([['id' => '700000000000000009', 'type' => 0, 'name' => 'general']], $channels)),
        'discord.test/api/v10/channels/*/messages' => Http::response(['id' => '1'], $post),
    ]);
}

test('typed in #goals, the goal is announced there as the answer', function () {
    serverWithGoals();

    $response = goal($this, ['period' => 'day', 'hours' => 2], guild: '555');

    expect($response->json('data.flags'))->toBe(0)
        ->and($response->json('data.content'))->toStartWith('🎯 <@4242> aims for **2h**');
    Http::assertNotSent(fn ($request) => $request->method() === 'POST');
});

test('typed elsewhere, the goal is shared in #goals and its author told so', function () {
    serverWithGoals();

    $response = goal($this, ['period' => 'day', 'hours' => 2], guild: '555', channel: '700000000000000009');

    expect($response->json('data.flags'))->toBe(64)
        ->and($response->json('data.content'))->toBe('✅ Goal set! Shared in <#'.GOAL_CHANNEL.'>.')
        ->and(FocusGoal::sole()->channel_id)->toBe(GOAL_CHANNEL);
    Http::assertSent(fn ($request) => $request->url() === 'https://discord.test/api/v10/channels/'.GOAL_CHANNEL.'/messages'
        && $request['content'] === '🎯 <@4242> aims for **2h** of focus today.'
        && $request['allowed_mentions'] === ['parse' => [], 'users' => []]);
});

test('without a #goals, the goal stays where it was typed', function () {
    serverWithGoals(channels: []);

    $response = goal($this, ['period' => 'day', 'hours' => 2], guild: '555', channel: '700000000000000009');

    expect($response->json('data.flags'))->toBe(0)
        ->and(FocusGoal::sole()->channel_id)->toBe('700000000000000009');
});

test('when #goals refuses the post, the goal stays where it was typed', function () {
    serverWithGoals(post: 403);

    $response = goal($this, ['period' => 'day', 'hours' => 2], guild: '555', channel: '700000000000000009');

    expect($response->json('data.flags'))->toBe(0)
        ->and($response->json('data.content'))->toStartWith('🎯')
        ->and(FocusGoal::sole()->channel_id)->toBe('700000000000000009');
});

test('#goals is found with an emoji before its name', function (string $name) {
    serverWithGoals(channels: [['id' => GOAL_CHANNEL, 'type' => 0, 'name' => $name]]);

    goal($this, ['period' => 'day', 'hours' => 2], guild: '555', channel: '700000000000000009');

    expect(FocusGoal::sole()->channel_id)->toBe(GOAL_CHANNEL);
})->with(['🎯・goals', '🎯│goals', '🎯-goals', '┃goals']);

test('a channel whose name only contains goals is not #goals', function () {
    serverWithGoals(channels: [['id' => GOAL_CHANNEL, 'type' => 0, 'name' => 'team-goals']]);

    goal($this, ['period' => 'day', 'hours' => 2], guild: '555', channel: '700000000000000009');

    expect(FocusGoal::sole()->channel_id)->toBe('700000000000000009');
});
