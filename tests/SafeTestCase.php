<?php

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * SafeTestCase — runtime guard that throws if tests ever connect to a non-SQLite database.
 *
 * This class is an additional safety layer on top of the bootstrap.php and phpunit.xml
 * configuration. It verifies the active database connection at setUp time rather than
 * relying solely on config values, ensuring no test can accidentally hit MySQL.
 *
 * PHR_TEST_DATABASE=pgsql or =mariadb instead allows a phr_test_* database on a local
 * PostgreSQL or MariaDB server.
 *
 * Includes RefreshDatabase trait to run migrations before each test.
 */
abstract class SafeTestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected function setUpTraits(): array
    {
        $traceDirectory = getenv('PHR_TEST_TRACE_DIR');
        if (is_string($traceDirectory) && $traceDirectory !== '') {
            file_put_contents(
                $traceDirectory.'/phr-test-worker-'.((int) getenv('TEST_TOKEN')).'.log',
                static::class.'::'.$this->name()."\n",
                FILE_APPEND,
            );
        }

        $this->assertDatabaseIsSafeSqlite();

        // MariaDB's AUTO_INCREMENT counters survive the rollback between tests too, as
        // PostgreSQL's sequences do below. Each goes back to where the migrations left it.
        // Resetting one is DDL, which commits, so it runs before this test's transaction opens.
        $mariadb = DB::connection()->getDriverName() === 'mariadb';
        $migrated = RefreshDatabaseState::$migrated;
        if ($mariadb && $migrated) {
            foreach (self::autoIncrements() as $table => $next) {
                $baseline = self::$migratedAutoIncrements[$table] ?? 1;
                if ($next > $baseline) {
                    DB::statement('ALTER TABLE '.DB::connection()->getQueryGrammar()->wrapTable($table).' AUTO_INCREMENT = '.$baseline);
                }
            }
        }

        $traits = parent::setUpTraits();

        if ($mariadb && ! $migrated && RefreshDatabaseState::$migrated) {
            // Just migrated, and nothing of this test's inserted yet.
            self::$migratedAutoIncrements = self::autoIncrements();
        }

        // PostgreSQL sequences survive the rollback between tests, and some tests rely
        // on ids starting at 1, as they do on a fresh SQLite database.
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::select("SELECT setval(c.oid::regclass, 1, false) FROM pg_class c WHERE c.relkind = 'S' AND c.relnamespace = 'public'::regnamespace");
        }

        return $traits;
    }

    /** @var array<string, int> each MariaDB table's next AUTO_INCREMENT once migrated */
    private static array $migratedAutoIncrements = [];

    /** @return array<string, int> */
    private static function autoIncrements(): array
    {
        $counters = [];
        foreach (DB::select('SELECT TABLE_NAME AS name, AUTO_INCREMENT AS next FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND AUTO_INCREMENT IS NOT NULL') as $table) {
            $counters[(string) $table->name] = (int) $table->next;
        }

        return $counters;
    }

    /**
     * Rows that break a foreign key. SQLite can defer checks during a restore;
     * PostgreSQL refuses them when they happen, so it has nothing left to report.
     *
     * @return list<object>
     */
    protected function foreignKeyViolations(): array
    {
        return DB::connection()->getDriverName() === 'sqlite' ? DB::select('PRAGMA foreign_key_check') : [];
    }

    /**
     * Assert that the active database connection is SQLite in-memory.
     *
     * @throws RuntimeException if the driver is not sqlite or the database is not :memory:
     */
    protected function assertDatabaseIsSafeSqlite(): void
    {
        $connection = DB::connection();
        $driverName = $connection->getDriverName();
        $database = $connection->getDatabaseName();

        if (
            in_array(getenv('PHR_TEST_DATABASE'), ['pgsql', 'mariadb'], true)
            && $driverName === getenv('PHR_TEST_DATABASE')
            && str_starts_with((string) $database, 'phr_test_')
            && in_array($connection->getConfig('host'), ['127.0.0.1', '::1', 'localhost'], true)
            // A MariaDB socket would be used instead of the host.
            && (string) $connection->getConfig('unix_socket') === ''
        ) {
            return;
        }

        if ($driverName !== 'sqlite') {
            throw new RuntimeException(
                "SAFETY ERROR: Tests must use SQLite, but '{$driverName}' connection is active. ".
                'Ensure phpunit.xml bootstrap points to tests/bootstrap.php.'
            );
        }

        if ($database !== ':memory:') {
            throw new RuntimeException(
                "SAFETY ERROR: Tests must use in-memory SQLite, but database is '{$database}'."
            );
        }
    }
}
