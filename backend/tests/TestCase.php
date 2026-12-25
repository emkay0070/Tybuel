<?php

namespace Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Create the application and migrate the test database without dropping tables.
     *
     * Test classes use Laravel's RefreshDatabase trait directly. In PHP, a trait
     * method used by the child class takes precedence over an inherited parent
     * method, so overriding refreshTestDatabase() or migrateDatabases() on this
     * class would be bypassed. Instead, migrate once before the trait runs and
     * mark the state as migrated; the trait then performs its normal per-test
     * transaction start and rollback lifecycle.
     *
     * `migrate` is used instead of Laravel's default `migrate:fresh` because
     * PostgreSQL can fail when DROP TABLE ... CASCADE drops a child table before
     * the loop reaches it. The test database is created empty, so `migrate`
     * creates the full schema on the first test and is a no-op thereafter.
     */
    public function createApplication()
    {
        $app = parent::createApplication();

        $this->guardAgainstProductionDb();

        if (isset($this->traitsUsedByTest[RefreshDatabase::class])) {
            $this->migrateTestDatabaseOnce($app);
        }

        return $app;
    }

    /**
     * Fail safely if any destructive test operation would target a database
     * that is not an explicitly authorized test connection.
     *
     * This is an allowlist, not a denylist: every connection used during tests
     * (app, runtime, admin/migration) must resolve to a database name that is
     * explicitly authorized for destructive test use. Unknown names are refused
     * even if they are not the known live database, so a typo or misconfigured
     * connection can never drop or migrate real data.
     *
     * The two-role PostgreSQL architecture is preserved: app (tybuel_app) for
     * runtime traffic, admin (tybuel_admin) for migrations/maintenance.
     *
     * Override the allowlist with AUTHORIZED_TEST_DATABASES (comma-separated).
     */
    private function guardAgainstProductionDb(): void
    {
        $isTesting = app()->environment('testing');
        if (!$isTesting) {
            return;
        }

        $connections = [
            'pgsql' => config('database.connections.pgsql.database') ?? env('DB_DATABASE'),
            'pgsql_tybuel' => config('database.connections.pgsql_tybuel.database')
                ?? env('TYBUEL_DB_DATABASE'),
            'pgsql_tybuel_admin' => config('database.connections.pgsql_tybuel_admin.database')
                ?? env('TYBUEL_ADMIN_DB_DATABASE'),
        ];

        $authorized = $this->authorizedTestDatabases();

        foreach ($connections as $connection => $database) {
            if (!in_array($database, $authorized, true)) {
                throw new \RuntimeException(
                    'REFUSING TO RUN TESTS: connection "' . $connection . '" targets "'
                    . $database . '", which is not an explicitly authorized test database. '
                    . 'Authorized test databases: ' . implode(', ', $authorized) . '. '
                    . 'Set DB_DATABASE, TYBUEL_DB_DATABASE and TYBUEL_ADMIN_DB_DATABASE '
                    . 'to an authorized test database (override via AUTHORIZED_TEST_DATABASES).'
                );
            }
        }
    }

    /**
     * Explicitly authorized test database names. Destructive test operations
     * (RefreshDatabase migrations/transactions) are only permitted against
     * these databases.
     *
     * @return list<string>
     */
    private function authorizedTestDatabases(): array
    {
        $configured = env('AUTHORIZED_TEST_DATABASES');
        $names = $configured
            ? array_values(array_filter(array_map('trim', explode(',', $configured))))
            : [];

        if (empty($names)) {
            $names = ['yo_salon_test'];
        }

        return array_values(array_unique($names));
    }

    /**
     * Run pending migrations once per test process.
     */
    private function migrateTestDatabaseOnce(Application $app): void
    {
        if (RefreshDatabaseState::$migrated) {
            return;
        }

        $seeder = $this->seeder();
        $parameters = [];

        if ($seeder || $this->shouldSeed()) {
            $parameters['--seed'] = true;
        }

        if ($seeder) {
            $parameters['--seeder'] = $seeder;
        }

        $kernel = $app->make(Kernel::class);
        $kernel->call('migrate', $parameters);
        $kernel->setArtisan(null);

        RefreshDatabaseState::$migrated = true;
    }
}
