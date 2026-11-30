<?php

namespace Tests\Support\Database;

use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Two independent sessions on the test database, to prove that a row lock serializes two
 * writers rather than only that a write re-reads its row (#488).
 *
 * The write under test runs on the default connection, the first session, and is paused
 * at a statement of its transaction with pauseAfter(). While it holds what it has locked
 * so far, the competing write runs on the second session with runOnSecondConnection().
 * That session waits at most a second for a lock (the first at most five), so nothing can
 * hang: assertWaitedForLock() checks the second write gave up on a lock wait, after
 * waiting, and nothing else. A test proves its lock is needed by removing it: the second
 * write then goes through while the first is paused, and the assertion fails.
 *
 * The second session sees only committed rows, so these tests do not run in RefreshDatabase's
 * transaction: their fixtures commit, and the database is migrated afresh after each test,
 * so nothing they write reaches another test. SQLite has no row locks, so they skip there.
 */
trait UsesSecondConnection
{
    protected const string SECOND_CONNECTION = 'phr_second_session';

    private const int FIRST_LOCK_WAIT_SECONDS = 5;

    private const int SECOND_LOCK_WAIT_SECONDS = 1;

    private ?string $firstConnection = null;

    /** @var list<string> */
    private array $secondStatements = [];

    private bool $recordingSecond = false;

    /** @return array<int, string|null> */
    protected function connectionsToTransact(): array
    {
        return DB::connection()->getDriverName() === 'sqlite' ? parent::connectionsToTransact() : [];
    }

    protected function setUpUsesSecondConnection(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->markTestSkipped('SQLite has no row locks, so a second session cannot be made to wait. These run on MariaDB and PostgreSQL.');
        }
        $this->firstConnection = DB::getDefaultConnection();
        config(['database.connections.'.self::SECOND_CONNECTION => config('database.connections.'.$this->firstConnection)]);
        self::boundLockWaits($this->firstConnection, self::FIRST_LOCK_WAIT_SECONDS);
        self::boundLockWaits(self::SECOND_CONNECTION, self::SECOND_LOCK_WAIT_SECONDS);
        self::assertNotSame(DB::connection($this->firstConnection)->getPdo(), DB::connection(self::SECOND_CONNECTION)->getPdo());
        self::assertSame(0, DB::connection($this->firstConnection)->transactionLevel(), 'The fixtures must commit for the second session to see them.');

        DB::listen(function (QueryExecuted $query): void {
            if ($this->recordingSecond && $query->connectionName === self::SECOND_CONNECTION) {
                $this->secondStatements[] = QuotedSql::of($query->sql);
            }
        });
    }

    protected function tearDownUsesSecondConnection(): void
    {
        if ($this->firstConnection === null) {
            return;
        }
        DB::setDefaultConnection($this->firstConnection);
        foreach ([$this->firstConnection, self::SECOND_CONNECTION] as $name) {
            while (DB::connection($name)->transactionLevel() > 0) {
                DB::connection($name)->rollBack();
            }
        }
        DB::purge(self::SECOND_CONNECTION);
        DB::connection($this->firstConnection)->disconnect();
        // The fixtures committed: the next test starts from a freshly migrated database.
        RefreshDatabaseState::$migrated = false;
    }

    /**
     * Once the first session runs, inside a transaction, a statement $matches accepts (its
     * SQL with identifiers in double quotes), run $whilePaused there and then. The first
     * session's transaction is paused at that point and holds what it has locked so far.
     * A failure inside $whilePaused is kept for assertPaused(), so the code under test
     * cannot swallow it.
     *
     * @param  Closure(string): bool  $matches
     */
    protected function pauseAfter(Closure $matches, Closure $whilePaused): PausePoint
    {
        $pause = new PausePoint;
        $first = (string) $this->firstConnection;
        DB::listen(static function (QueryExecuted $query) use ($pause, $first, $matches, $whilePaused): void {
            if ($pause->reached || $query->connectionName !== $first || DB::connection($first)->transactionLevel() < 1 || ! $matches(QuotedSql::of($query->sql))) {
                return;
            }
            $pause->reached = true;
            try {
                $whilePaused();
            } catch (Throwable $failure) {
                $pause->failure = $failure;
            }
        });

        return $pause;
    }

    protected function assertPaused(PausePoint $pause): void
    {
        if ($pause->failure !== null) {
            throw $pause->failure;
        }
        self::assertTrue($pause->reached, 'The first session never reached the statement it pauses after.');
    }

    /**
     * Run $write on the second session (the default connection meanwhile), keeping what it
     * threw rather than letting it reach the paused first session.
     */
    protected function runOnSecondConnection(Closure $write): SecondConnectionRun
    {
        $previous = DB::getDefaultConnection();
        DB::setDefaultConnection(self::SECOND_CONNECTION);
        $this->secondStatements = [];
        $this->recordingSecond = true;
        $started = hrtime(true);
        $result = null;
        $error = null;
        try {
            $result = $write();
        } catch (Throwable $thrown) {
            $error = $thrown;
        } finally {
            $this->recordingSecond = false;
            DB::setDefaultConnection($previous);
            while (DB::connection(self::SECOND_CONNECTION)->transactionLevel() > 0) {
                DB::connection(self::SECOND_CONNECTION)->rollBack();
            }
        }

        return new SecondConnectionRun($result, $error, (hrtime(true) - $started) / 1e9, $this->secondStatements);
    }

    /** The second write gave up waiting for a lock, after waiting for it, and for no other reason. */
    protected function assertWaitedForLock(SecondConnectionRun $run, string $message): void
    {
        $exception = $run->error;
        while ($exception !== null && ! $exception instanceof QueryException) {
            $exception = $exception->getPrevious();
        }
        self::assertInstanceOf(QueryException::class, $exception, $message.' (it '.($run->error === null ? 'went through' : 'failed with '.$run->error::class.': '.$run->error->getMessage()).')');
        self::assertTrue(self::isLockWaitTimeout($exception), $message.' (it failed with '.$exception->getMessage().')');
        self::assertGreaterThanOrEqual(self::SECOND_LOCK_WAIT_SECONDS * 0.9, $run->seconds, $message.' (it did not wait)');
    }

    protected static function isLockWaitTimeout(QueryException $exception): bool
    {
        return match (DB::connection($exception->getConnectionName())->getDriverName()) {
            // ER_LOCK_WAIT_TIMEOUT
            'mariadb', 'mysql' => (int) ($exception->errorInfo[1] ?? 0) === 1205,
            // lock_not_available
            'pgsql' => $exception->getCode() === '55P03',
            default => false,
        };
    }

    private static function boundLockWaits(string $connection, int $seconds): void
    {
        $session = DB::connection($connection);
        if ($session->getDriverName() === 'pgsql') {
            $session->statement("SET lock_timeout = '{$seconds}s'");

            return;
        }
        // Row locks, and the metadata locks DDL would wait on.
        $session->statement("SET SESSION innodb_lock_wait_timeout = {$seconds}");
        $session->statement("SET SESSION lock_wait_timeout = {$seconds}");
    }
}
