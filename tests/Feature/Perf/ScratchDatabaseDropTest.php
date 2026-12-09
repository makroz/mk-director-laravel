<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Mk\Director\Perf\ScratchDatabase;
use Mk\Director\Tests\MkLaravelTestCase;

uses(MkLaravelTestCase::class);

/**
 * Dropping the scratch database when PostgreSQL refuses `with (force)`.
 *
 * Measured on PostgreSQL 18.1 with autovacuum on and a role that is not a superuser: an autovacuum worker enters the
 * freshly loaded scratch database, and `drop database ... with (force)` answers SQLSTATE 42501 "permission denied to
 * terminate process", because ending that worker needs `pg_signal_autovacuum_worker`. It happened in one run out of
 * two. A plain `drop database` has no such limit: the server ends the autovacuum workers itself.
 *
 * No server here: the connection is a recorder, so the refusal is the same on every run.
 */

/** A PostgreSQL connection that records what it is asked and refuses the forced drop `$refusals` times. */
function scratchDropRecorder(int $refusals, string $sqlState = '42501'): object
{
    $log = new class
    {
        /** @var list<string> */
        public array $sql = [];
    };

    Connection::resolverFor('pgsql', function ($pdo, $database, $prefix, $config) use ($log, $refusals, $sqlState) {
        return new class(fn () => throw new LogicException('no server in this test'), $database, $prefix, $config, $log, $refusals, $sqlState) extends PostgresConnection
        {
            public function __construct($pdo, $database, $prefix, $config, private object $log, private int $refusals, private string $sqlState)
            {
                parent::__construct($pdo, $database, $prefix, $config);
            }

            public function statement($query, $bindings = [])
            {
                $this->log->sql[] = $query;
                if (str_contains($query, 'with (force)') && $this->refusals-- > 0) {
                    $previous = new PDOException('ERROR:  permission denied to terminate process');
                    (new ReflectionProperty(Exception::class, 'code'))->setValue($previous, $this->sqlState);

                    throw new QueryException('pgsql', $query, $bindings, $previous);
                }

                return true;
            }

            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
            {
                $this->log->sql[] = $query.' -- '.implode(',', $bindings);

                return [];
            }
        };
    });

    // The package test case binds a Capsule manager, which cannot purge a connection: the real manager, as in an app.
    DB::swap(new DatabaseManager(app(), new ConnectionFactory(app())));
    config([
        'database.default' => 'app',
        'database.connections.app' => ['driver' => 'pgsql', 'host' => '127.0.0.1', 'database' => 'shop', 'username' => 'u', 'password' => 'p'],
    ]);

    return $log;
}

afterEach(function () {
    // The resolver is static: without this every later pgsql connection of the suite would be the recorder.
    (new ReflectionProperty(Connection::class, 'resolvers'))->setValue(null, []);
});

test('a forced drop refused for lack of privilege ends its own sessions and drops without force', function () {
    $log = scratchDropRecorder(refusals: 1);

    (new ScratchDatabase)->discard(ScratchDatabase::SUFFIX);

    expect($log->sql)->toHaveCount(3)
        ->and($log->sql[0])->toBe('drop database if exists "shop_mk_studio_perf" with (force)')
        // Only this role's sessions, never the connection that is doing the drop.
        ->and($log->sql[1])->toContain('pg_terminate_backend(pid)')
        ->and($log->sql[1])->toContain('usename = current_user')
        ->and($log->sql[1])->toContain('pid <> pg_backend_pid()')
        ->and($log->sql[1])->toEndWith('-- shop_mk_studio_perf')
        ->and($log->sql[2])->toBe('drop database if exists "shop_mk_studio_perf"');
});

test('CONTROL: a forced drop that goes through runs nothing else', function () {
    $log = scratchDropRecorder(refusals: 0);

    (new ScratchDatabase)->discard(ScratchDatabase::SUFFIX);

    expect($log->sql)->toBe(['drop database if exists "shop_mk_studio_perf" with (force)']);
});

test('CONTROL: any other failure of the forced drop is not swallowed', function () {
    $log = scratchDropRecorder(refusals: 1, sqlState: '08006');

    expect(fn () => (new ScratchDatabase)->discard(ScratchDatabase::SUFFIX))->toThrow(QueryException::class);
    expect($log->sql)->toHaveCount(1);
});
