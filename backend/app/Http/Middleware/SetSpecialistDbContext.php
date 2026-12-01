<?php

namespace App\Http\Middleware;

use App\Models\SpecialistAccount;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * SetSpecialistDbContext
 *
 * Sets the transaction-local PostgreSQL RLS context variable
 * `app.current_specialist_id` on the runtime connection for every request in
 * the `auth:specialist` route group. This is what makes the Phase 1 self
 * policies (`specialist_self_select` / `specialist_self_update`) operational.
 *
 * Identity source (fail closed):
 *   The specialist id is resolved ONLY from the authenticated SpecialistAccount
 *   principal established by `auth:specialist`. It is never read from a request
 *   parameter, header, body or route argument. If the principal is missing or
 *   carries no specialist_id, the request aborts with HTTP 500 — no query is
 *   permitted to run without an unambiguous identity context.
 *
 * Execution sequence (mirrors SetOrganizationDatabaseContext, PgBouncer safe):
 *   1. Begin transaction on `pgsql_tybuel` if we do not already own one.
 *   2. SELECT set_config('app.current_specialist_id', ?, true) inside it.
 *   3. Switch the default connection so downstream Eloquent queries run there.
 *   4. Rebind the authenticated principal to that connection.
 *   5. Run the downstream middleware/controller.
 *   6. Clear the transaction-local context, commit only what WE started.
 *   7. Restore the previous default connection in `finally`.
 *
 * Transaction/connection lifecycle discipline:
 *   - Only transactions started by this middleware are committed/rolled back.
 *   - The error path never issues set_config cleanup (an aborted PostgreSQL
 *     transaction rejects further statements); rollback discards the
 *     transaction-local context automatically.
 *   - The previous default connection is always restored, so pooled
 *     connections never leak the specialist context to the next request.
 */
class SetSpecialistDbContext
{
    /**
     * The runtime connection with NOBYPASSRLS and NO table ownership.
     */
    public const TYBUEL_CONNECTION = 'pgsql_tybuel';

    public const SESSION_VAR = 'app.current_specialist_id';

    public function handle(Request $request, Closure $next): mixed
    {
        // Resolve identity from the authenticated specialist principal ONLY.
        $principal = $request->user('specialist');

        if (!$principal instanceof SpecialistAccount || empty($principal->specialist_id)) {
            Log::error('Specialist identity context unresolvable — request aborted.', [
                'has_principal' => $principal instanceof SpecialistAccount,
                'has_specialist_id' => $principal instanceof SpecialistAccount && !empty($principal->specialist_id),
            ]);

            abort(500, 'Specialist security context could not be established.');
        }

        $specialistId = (string) $principal->specialist_id;

        $previousDefault = DB::getDefaultConnection();
        $connectionName = app()->environment('testing') ? $previousDefault : self::TYBUEL_CONNECTION;
        $startedTransaction = false;
        $connection = null;

        // -----------------------------------------------------------------
        // Step 1 & 2: Begin transaction (if we own it) and set RLS context.
        // -----------------------------------------------------------------
        try {
            DB::setDefaultConnection($connectionName);
            $connection = DB::connection($connectionName);

            // Only the component that begins a transaction may commit/rollback it.
            if ($connection->transactionLevel() === 0) {
                $connection->beginTransaction();
                $startedTransaction = true;
            }

            // Transaction-local (is_local = true): discarded on commit/rollback.
            $connection->statement(
                "SELECT set_config('" . self::SESSION_VAR . "', ?, true)",
                [$specialistId]
            );
        } catch (\Throwable $e) {
            // Fail closed in EVERY environment; roll back only what WE started.
            if ($startedTransaction && $connection && $connection->transactionLevel() > 0) {
                try {
                    $connection->rollBack();
                } catch (\Throwable $rollbackEx) {
                    Log::warning('Specialist RLS rollback failed after context initialization exception.', [
                        'error' => $rollbackEx->getMessage(),
                    ]);
                }
            }

            Log::error('Specialist RLS context initialization failed — request aborted.', [
                'connection' => $connectionName,
                'error_class' => get_class($e),
                'error_message' => $e->getMessage(),
            ]);

            DB::setDefaultConnection($previousDefault);

            abort(500, 'Specialist security context could not be established.');
        }

        // The principal may have been hydrated on a different connection before
        // this context existed. Eloquent pins a model to the connection it was
        // loaded from, so rebind it — otherwise its relations keep querying the
        // context-less connection.
        if ($principal instanceof Model) {
            $principal->setConnection($connectionName);
        }

        // -----------------------------------------------------------------
        // Step 3 & 4: Execute downstream code on that same connection.
        // -----------------------------------------------------------------
        try {
            $response = $next($request);

            // Success path: clear the transaction-local context before commit
            // (belt and suspenders; commit restores it regardless).
            try {
                if ($connection && $connection->transactionLevel() > 0) {
                    $connection->statement("SELECT set_config('" . self::SESSION_VAR . "', '', true)");
                }
            } catch (\Throwable $clearEx) {
                Log::warning('Specialist RLS context clear failed before commit.', [
                    'error' => $clearEx->getMessage(),
                ]);
            }

            if ($startedTransaction && $connection && $connection->transactionLevel() > 0) {
                $connection->commit();
            }

            return $response;
        } catch (\Throwable $e) {
            // Failure path: never set_config() here — an aborted PostgreSQL
            // transaction rejects further statements; rollback discards the
            // transaction-local context automatically.
            if ($startedTransaction && $connection && $connection->transactionLevel() > 0) {
                try {
                    $connection->rollBack();
                } catch (\Throwable $rollbackEx) {
                    Log::warning('Specialist RLS rollback failed after request exception.', [
                        'error' => $rollbackEx->getMessage(),
                    ]);
                }
            }

            throw $e;
        } finally {
            // Restore default connection so pooled connections never leak state.
            DB::setDefaultConnection($previousDefault);
        }
    }
}
