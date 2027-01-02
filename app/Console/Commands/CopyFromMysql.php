<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class CopyFromMysql extends Command
{
    protected $signature = 'db:copy-from-mysql';

    protected $description = 'Copy the data of the old MySQL database into an empty Postgres one';

    /** Each table after the ones it refers to, with its primary key. */
    private const TABLES = [
        'users' => 'id',
        'password_reset_tokens' => 'email',
        'sessions' => 'id',
        'setting_categories' => 'id',
        'settings' => 'id',
        'user_settings' => 'id',
        'projects' => 'id',
        'tasks' => 'id',
        'focused_sessions' => 'id',
        'stats' => 'id',
        'activity_rooms' => 'id',
        'activity_launches' => 'id',
        'click_counts' => 'id',
        'community_members' => 'discord_id',
        'focus_goals' => 'id',
    ];

    private const NOT_COPIED = ['cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'migrations'];

    private const CHUNK = 500;

    public function handle(): int
    {
        $old = DB::connection('old_mysql');
        $new = DB::connection();

        if ($new->getDriverName() !== 'pgsql') {
            $this->error('The default connection must be Postgres.');

            return self::FAILURE;
        }

        try {
            $old->statement('SET SESSION TRANSACTION READ ONLY');
            $old->beginTransaction();

            $new->transaction(function () use ($old, $new) {
                $this->checkTables($old, $new);

                foreach (self::TABLES as $table => $key) {
                    $this->copy($old, $new, $table, $key);
                }
            });
        } catch (QueryException $e) {
            // The full message holds the values of the rows.
            $this->error('Nothing was copied: '.strtok((string) $e->getPrevious()?->getMessage(), "\n"));

            return self::FAILURE;
        } catch (RuntimeException $e) {
            $this->error('Nothing was copied: '.$e->getMessage());

            return self::FAILURE;
        } finally {
            $old->disconnect();
        }

        $this->info('Every row was copied and is identical in Postgres.');

        return self::SUCCESS;
    }

    private function checkTables(Connection $old, Connection $new): void
    {
        $tables = array_column($old->getSchemaBuilder()->getTables($old->getDatabaseName()), 'name');
        $unknown = array_diff($tables, array_keys(self::TABLES), self::NOT_COPIED);

        if ($unknown) {
            throw new RuntimeException('MySQL has tables this command does not know: '.implode(', ', $unknown).'.');
        }

        foreach (array_keys(self::TABLES) as $table) {
            $columns = $old->getSchemaBuilder()->getColumnListing($table);
            $expected = $new->getSchemaBuilder()->getColumnListing($table);

            if (array_diff($columns, $expected) || array_diff($expected, $columns)) {
                throw new RuntimeException("$table does not have the same columns in both databases.");
            }

            if ($new->table($table)->exists()) {
                throw new RuntimeException("$table already has rows in Postgres.");
            }
        }
    }

    private function copy(Connection $old, Connection $new, string $table, string $key): void
    {
        $types = array_column($new->getSchemaBuilder()->getColumns($table), 'type_name', 'name');

        $old->table($table)->chunkById(self::CHUNK, function ($rows) use ($new, $table, $key, $types) {
            $rows = $rows->map(fn ($row) => $this->convert((array) $row, $types));
            $new->table($table)->insert($rows->all());

            $copies = $new->table($table)->whereIn($key, $rows->pluck($key))->get()->keyBy($key);

            foreach ($rows as $row) {
                $this->compare($table, $row, (array) $copies->get($row[$key]), $types);
            }
        }, $key);

        $count = $old->table($table)->count();

        if ($new->table($table)->count() !== $count) {
            throw new RuntimeException("$table does not have the same number of rows in both databases.");
        }

        if ($types[$key] === 'int8') {
            $this->moveCounter($new, $table);
        }

        $this->line("$table: $count rows");
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, string>  $types
     * @return array<string, mixed>
     */
    private function convert(array $row, array $types): array
    {
        foreach ($row as $column => $value) {
            $row[$column] = match (true) {
                $value === null => null,
                $types[$column] === 'bool' => (bool) $value,
                // A plain cast to string keeps 14 digits only.
                is_float($value) => json_encode($value),
                default => $value,
            };
        }

        return $row;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $copy
     * @param  array<string, string>  $types
     */
    private function compare(string $table, array $row, array $copy, array $types): void
    {
        foreach ($row as $column => $value) {
            if (! array_key_exists($column, $copy)
                || $this->comparable($value, $types[$column]) !== $this->comparable($copy[$column], $types[$column])) {
                throw new RuntimeException("$table.$column is not the same in both databases.");
            }
        }
    }

    private function comparable(mixed $value, string $type): mixed
    {
        return match (true) {
            $value === null => null,
            $type === 'float8' => (float) $value,
            $type === 'json' => $this->sorted(json_decode($value, true, flags: JSON_THROW_ON_ERROR)),
            default => $value,
        };
    }

    private function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map($this->sorted(...), $value);
    }

    private function moveCounter(Connection $new, string $table): void
    {
        $highest = $new->table($table)->max('id');

        if ($highest === null) {
            return;
        }

        $counter = $new->scalar('select pg_get_serial_sequence(?, ?)', [$table, 'id']);
        $new->select('select setval(?::regclass, ?)', [$counter, $highest]);

        if ($new->scalar("select last_value from $counter") < $highest) {
            throw new RuntimeException("The ID counter of $table is too low.");
        }
    }
}
