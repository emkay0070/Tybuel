<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * SetPortalCustomerDbContext
 *
 * Customers are platform-global (they may book across organizations), so
 * organization-scoped RLS cannot represent their access. This middleware
 * publishes the authenticated customer's id as a transaction-local PostgreSQL
 * session variable (`app.current_customer_id`) so the `bookings` RLS policy
 * can recognise rows the customer owns — across every organization.
 *
 * Mirrors SetOrganizationDatabaseContext:
 *   1. Begin a transaction on the current default connection (if we own it).
 *   2. set_config('app.current_customer_id', ?, true) — transaction-local, so
 *      it is discarded automatically on commit/rollback and never leaks to the
 *      next pooled request.
 *   3. Run the rest of the portal chain inside that transaction.
 *   4. Commit (success) or roll back (exception) only transactions we started.
 *
 * The value comes from the authenticated portal account only — it is never
 * read from client input, so the customer clause of the policy cannot be
 * spoofed.
 */
class SetPortalCustomerDbContext
{
    public function handle(Request $request, Closure $next): mixed
    {
        $portalAccount = Auth::guard('portal')->user();
        $customerId = $portalAccount?->customer_id;

        $previousDefault = DB::getDefaultConnection();
        $connection = DB::connection($previousDefault);
        $startedTransaction = false;

        try {
            if ($connection->transactionLevel() === 0) {
                $connection->beginTransaction();
                $startedTransaction = true;
            }

            $connection->statement(
                "SELECT set_config('app.current_customer_id', ?, true)",
                [(string) ($customerId ?? '')]
            );
        } catch (\Throwable $e) {
            if ($startedTransaction && $connection->transactionLevel() > 0) {
                try {
                    $connection->rollBack();
                } catch (\Throwable $rollbackEx) {
                    Log::warning('Portal customer RLS rollback failed.', [
                        'error' => $rollbackEx->getMessage(),
                    ]);
                }
            }

            Log::error('Portal customer RLS context initialization failed — request aborted.', [
                'error_class' => get_class($e),
                'error_message' => $e->getMessage(),
            ]);

            abort(500, 'Customer security context could not be established.');
        }

        try {
            $response = $next($request);

            if ($startedTransaction && $connection->transactionLevel() > 0) {
                // Belt and suspenders: commit discards the transaction-local
                // variable anyway; clearing first mirrors the org middleware.
                try {
                    $connection->statement("SELECT set_config('app.current_customer_id', '', true)");
                } catch (\Throwable $clearEx) {
                    Log::warning('Portal customer RLS context clear failed before commit.', [
                        'error' => $clearEx->getMessage(),
                    ]);
                }
                $connection->commit();
            }

            return $response;
        } catch (\Throwable $e) {
            if ($startedTransaction && $connection->transactionLevel() > 0) {
                try {
                    $connection->rollBack();
                } catch (\Throwable $rollbackEx) {
                    Log::warning('Portal customer RLS rollback failed.', [
                        'error' => $rollbackEx->getMessage(),
                    ]);
                }
            }

            throw $e;
        } finally {
            DB::setDefaultConnection($previousDefault);
        }
    }
}
