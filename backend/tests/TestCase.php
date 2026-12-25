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
     * Fail safely if any destructive test operation would target the real
     * development or production database instead of the authorized test DB.
     *
     * The two-role PostgreSQL architecture is preserved: app (tybuel_app) for
     * runtime traffic, admin (tybuel_admin) for migrations/maintenance. Both
     * must resolve to yo_salon_test during automated tests.
     */
    private function guardAgainstProductionDb(): void
    {
        $database = config('database.connections.pgsql.database') ?? env('DB_DATABASE');
        $runtimeDatabase = config('database.connections.pgsql_tybuel.database')
            ?? env('TYBUEL_DB_DATABASE');
        $adminDatabase = config('database.connections.pgsql_tybuel_admin.database')
            ?? env('TYBUEL_ADMIN_DB_DATABASE');

        $isTesting = app()->environment('testing');
        $isProdDb = $database === 'tybuel';
        $isProdRuntimeDb = $runtimeDatabase === 'tybuel';
        $isProdAdminDb = $adminDatabase === 'tybuel';

        if ($isTesting && ($isProdDb || $isProdRuntimeDb || $isProdAdminDb)) {
            throw new \RuntimeException(
                'REFUSING TO RUN TESTS: database connection targets live dev/production DB. '
                . 'pgsql.database=' . $database
                . ', pgsql_tybuel.database=' . $runtimeDatabase
                . ', pgsql_tybuel_admin.database=' . $adminDatabase
                . '. Set DB_DATABASE=yo_salon_test, TYBUEL_DB_DATABASE=yo_salon_test and TYBUEL_ADMIN_DB_DATABASE=yo_salon_test.'
            );
        }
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
