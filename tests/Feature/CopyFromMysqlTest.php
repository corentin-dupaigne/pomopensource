<?php

use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

// The name is checked because the MySQL database is emptied before each test.
$ready = fn () => DB::getDriverName() === 'pgsql'
    && config('database.connections.old_mysql.database') === 'old_testing';

function oldDatabase(): Connection
{
    return DB::connection('old_mysql');
}

function fillOldDatabase(): void
{
    $at = ['created_at' => '2026-03-29 01:30:00', 'updated_at' => '2026-10-25 02:30:00'];

    oldDatabase()->table('users')->insert([
        ['id' => 3, 'name' => 'Zoé 🍅', 'email' => 'zoe@example.com', 'password' => 'hash', 'discord_id' => null, 'show_subjects_notice' => 1] + $at,
        ['id' => 41, 'name' => "O'Neil \\ \"x\"", 'email' => null, 'password' => null, 'discord_id' => 'discord-41', 'show_subjects_notice' => 0] + $at,
    ]);
    oldDatabase()->table('sessions')->insert(['id' => 'AbC', 'user_id' => 3, 'payload' => base64_encode('payload'), 'last_activity' => 1766448000]);
    oldDatabase()->table('stats')->insert(['id' => 7, 'user_id' => 3, 'minute_focused' => '0.30000000000000004'] + $at);
    oldDatabase()->table('projects')->insert(['id' => 5, 'user_id' => 3, 'name' => 'Thesis'] + $at);
    oldDatabase()->table('focused_sessions')->insert([
        ['id' => 8, 'user_id' => 3, 'project_id' => 5, 'started_at' => '2026-03-29 02:30:00', 'ended_at' => null, 'minute_focused' => 25] + $at,
        // Its project was deleted.
        ['id' => 9, 'user_id' => 3, 'project_id' => 999, 'started_at' => '2026-10-25 02:30:00', 'ended_at' => '2026-10-25 02:55:00', 'minute_focused' => 25] + $at,
    ]);
    oldDatabase()->table('activity_rooms')->insert(['id' => 2, 'instance_id' => 'i-1', 'duration' => 1500, 'remaining' => 10, 'ends_at_ms' => 1766448000123, 'durations' => '{"pomodoro": 25, "break": {"short": 5, "long": 15}}'] + $at);
    oldDatabase()->table('click_counts')->insert(['id' => 4, 'day' => '2026-11-16', 'context' => 'web', 'element' => 'start', 'clicks' => 12]);
}

beforeEach(function () use ($ready) {
    if ($ready()) {
        Artisan::call('migrate:fresh', ['--database' => 'old_mysql', '--force' => true]);
    }
});

test('every row is copied as it is', function () {
    fillOldDatabase();

    $this->artisan('db:copy-from-mysql')->assertSuccessful();

    $zoe = User::find(3);
    expect($zoe->name)->toBe('Zoé 🍅')
        ->and($zoe->show_subjects_notice)->toBeTrue()
        ->and($zoe->getRawOriginal('created_at'))->toBe('2026-03-29 01:30:00')
        ->and(User::find(41)->show_subjects_notice)->toBeFalse()
        ->and(User::find(41)->email)->toBeNull()
        ->and((float) DB::table('stats')->value('minute_focused'))->toBe(0.30000000000000004)
        ->and(DB::table('focused_sessions')->find(9)->project_id)->toBe(999)
        ->and(DB::table('activity_rooms')->value('ends_at_ms'))->toBe(1766448000123)
        ->and(json_decode(DB::table('activity_rooms')->value('durations'), true)['break']['long'])->toBe(15)
        ->and(DB::table('click_counts')->value('clicks'))->toBe(12);
})->skip(fn () => ! $ready(), 'Needs MySQL and Postgres.');

test('more rows than one batch are all copied', function () {
    oldDatabase()->table('activity_launches')->insert(array_map(
        fn ($i) => ['instance_id' => "i-$i", 'kind' => 'guild', 'created_at' => '2026-12-01 10:00:00'],
        range(1, 1201),
    ));

    $this->artisan('db:copy-from-mysql')->assertSuccessful();

    expect(DB::table('activity_launches')->distinct()->count('instance_id'))->toBe(1201);
})->skip(fn () => ! $ready(), 'Needs MySQL and Postgres.');

test('new rows get IDs above the copied ones', function () {
    fillOldDatabase();

    $this->artisan('db:copy-from-mysql')->assertSuccessful();

    expect(User::factory()->create()->id)->toBe(42);
})->skip(fn () => ! $ready(), 'Needs MySQL and Postgres.');

test('it refuses a Postgres database that has rows', function () {
    fillOldDatabase();
    User::factory()->create();

    $this->artisan('db:copy-from-mysql')
        ->expectsOutputToContain('users already has rows in Postgres.')
        ->assertFailed();

    expect(User::count())->toBe(1);
})->skip(fn () => ! $ready(), 'Needs MySQL and Postgres.');

test('it refuses a table it does not know', function () {
    oldDatabase()->statement('create table surprises (id int)');

    $this->artisan('db:copy-from-mysql')->expectsOutputToContain('surprises')->assertFailed();
})->skip(fn () => ! $ready(), 'Needs MySQL and Postgres.');

test('a row Postgres refuses leaves it empty, and its values out of the logs', function () {
    fillOldDatabase();
    oldDatabase()->statement('SET FOREIGN_KEY_CHECKS=0');
    oldDatabase()->table('stats')->insert(['id' => 8, 'user_id' => 987654]);

    $this->artisan('db:copy-from-mysql')
        ->expectsOutputToContain('Nothing was copied')
        ->doesntExpectOutputToContain('987654')
        ->assertFailed();

    expect(User::count())->toBe(0);
})->skip(fn () => ! $ready(), 'Needs MySQL and Postgres.');

test('a value that changed on the way fails the copy', function () {
    fillOldDatabase();
    DB::unprepared('create function spoil() returns trigger as $$ begin new.clicks := new.clicks + 1; return new; end $$ language plpgsql;
        create trigger spoil before insert on click_counts for each row execute function spoil();');

    $this->artisan('db:copy-from-mysql')
        ->expectsOutputToContain('click_counts.clicks is not the same in both databases.')
        ->assertFailed();

    expect(User::count())->toBe(0);
})->skip(fn () => ! $ready(), 'Needs MySQL and Postgres.');

test('it only writes to Postgres', function () {
    $this->artisan('db:copy-from-mysql')
        ->expectsOutputToContain('The default connection must be Postgres.')
        ->assertFailed();
})->skip(fn () => DB::getDriverName() === 'pgsql', 'Needs another database than Postgres.');
