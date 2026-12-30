# TYBUEL PostgreSQL superuser CLI migrations

TYBUEL defines a separate **pgsql_tybuel_superuser** connection for exceptional
administrative CLI migrations. It uses the existing PostgreSQL **postgres**
role. It does not change the default connection or replace
**pgsql_tybuel** / **pgsql_tybuel_admin**.

The connection is not for HTTP traffic, queue workers, scheduled business
operations, or tenant queries. It must never be the Laravel default and must
not be available to the production web or worker processes.

## Credential handling

Do not put **TYBUEL_SUPERUSER_DB_PASSWORD** in a checked-in file, the production
web application's environment, a web or worker service definition, or a
production configuration cache. Do not run config:cache while superuser
variables are present. The connection has no default username or password.
Keep the secret in the approved password manager or secret manager.

For development, start a private PowerShell session in backend, enter the
password at the masked prompt, and keep it in process-scoped variables only.
The finally block removes the variables even when Artisan fails.

~~~powershell
$securePassword = Read-Host 'PostgreSQL superuser password' -AsSecureString
$passwordPointer = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($securePassword)
try {
    $env:TYBUEL_SUPERUSER_DB_HOST = '127.0.0.1'
    $env:TYBUEL_SUPERUSER_DB_PORT = '5433'
    $env:TYBUEL_SUPERUSER_DB_DATABASE = 'tybuel'
    $env:TYBUEL_SUPERUSER_DB_USERNAME = 'postgres'
    $env:TYBUEL_SUPERUSER_DB_PASSWORD = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($passwordPointer)
    $env:APP_CONFIG_CACHE = Join-Path $env:TEMP ('tybuel-cli-config-' + [guid]::NewGuid().ToString() + '.php')

    php artisan migrate --database=pgsql_tybuel_superuser --force --path=database/migrations/2026_12_25_000005_global_specialist_occupancy_check.php
}
finally {
    Remove-Item Env:TYBUEL_SUPERUSER_DB_HOST, Env:TYBUEL_SUPERUSER_DB_PORT, Env:TYBUEL_SUPERUSER_DB_DATABASE, Env:TYBUEL_SUPERUSER_DB_USERNAME, Env:TYBUEL_SUPERUSER_DB_PASSWORD, Env:APP_CONFIG_CACHE -ErrorAction SilentlyContinue
    [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($passwordPointer)
    $securePassword.Dispose()
}
~~~

For production, an authorized operator should run the same migration from an
isolated administrative shell on an approved maintenance host. Inject the
existing postgres secret from the approved secret manager into that one
process only, with **TYBUEL_SUPERUSER_DB_USERNAME=postgres** and the dedicated
**TYBUEL_SUPERUSER_DB_PASSWORD** variable. Clear those variables immediately
after the command. Set **APP_CONFIG_CACHE** to a unique nonexistent temporary
absolute path for the CLI process. Laravel will then load source configuration
for that process while leaving the production web application's existing
configuration cache untouched. Keep superuser variables absent from web and
worker environments and from any configuration-cache build. This is a
procedure only. It does not authorize production access or deployment.

## Exceptional migration order

Run these migrations in this exact order. Migration `000005` creates the
global occupancy function and assigns it to `tybuel_dependency_definer`.
Migration `000006` replaces that function with the projected-queue conflict
logic. Migration `000007` grants the definer role the additional read access
needed by that projection. Do not skip or reorder these steps.

Use a separate one-off CLI process for each migration, following the
credential-handling procedure above. Each command targets only its named
migration:

~~~sh
php artisan migrate --database=pgsql_tybuel_superuser --force --path=database/migrations/2026_12_25_000005_global_specialist_occupancy_check.php
php artisan migrate --database=pgsql_tybuel_superuser --force --path=database/migrations/2026_12_25_000006_projected_specialist_queue_conflicts.php
php artisan migrate --database=pgsql_tybuel_superuser --force --path=database/migrations/2026_12_25_000007_grant_queue_projection_reads.php
~~~

Migration `000008_add_delay_notification_recipients_and_deduplication` uses
Laravel schema operations to alter `notifications`. Run it explicitly through
`pgsql_tybuel_admin` (the configured `tybuel_admin` DDL role), not through the
runtime `tybuel_app` role and not through the superuser connection:

~~~sh
php artisan migrate --database=pgsql_tybuel_admin --force --path=database/migrations/2026_12_25_000008_add_delay_notification_recipients_and_deduplication.php
~~~

During automated tests, this migration resolves to the guarded
pgsql_tybuel_admin test connection. In development and production CLI
environments, it resolves to pgsql_tybuel_superuser.

## Verification

After an authorized development migration, confirm the status of `000005`,
`000006` and `000007` with:

~~~sh
php artisan migrate:status --database=pgsql_tybuel_superuser
~~~

Inspect function ownership and grants using an authorized admin session.
Confirm the function owner is `tybuel_dependency_definer`, its execute grant
is limited to `tybuel_app`, and the definer has only the required reads. Then
call the function through DB::connection('pgsql_tybuel') as the runtime role
with an authorized provider and assigned Specialist. Verify a known
overlapping appointment returns true, and an authorized non-overlapping
interval returns false. The runtime call returns only a boolean. Do not use
the superuser connection for runtime verification.

The migration-owned function is owned by the existing
tybuel_dependency_definer NOLOGIN role. It has a fixed search path, rejects
unassigned or inactive Specialist/provider pairs, validates any excluded
booking against that same provider and Specialist, and grants execution only
to tybuel_app.
