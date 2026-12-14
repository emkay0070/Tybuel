<?php

namespace App\Services;

use App\Models\PlatformAdminAuditLog;
use App\Support\TenantBootstrap;
use Illuminate\Support\Facades\DB;

/**
 * PlatformAuditService — read-only, centralised administrative audit
 * visibility across the existing audit infrastructure.
 *
 * Source records are never modified and domain ownership is preserved: each
 * domain still lives in its own table and this service only projects a
 * normalised, paginated view over it. There is no delete or edit path.
 *
 * Credential-shaped keys (password, secret, token, hash, key) are stripped
 * from any decoded payload before it leaves the server.
 */
class PlatformAuditService
{
    public const DOMAINS = ['financial', 'ecosystem', 'administrator', 'settings', 'system_operation'];

    private const SENSITIVE_KEY_PATTERN = '/password|secret|token|hash|credential|api_key|private_key/i';

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function list(array $filters): array
    {
        $domain = (string) ($filters['domain'] ?? '');
        if ($domain !== '' && !in_array($domain, self::DOMAINS, true)) {
            abort(422, 'Unsupported audit domain.');
        }

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 20)));
        $page = max(1, (int) ($filters['page'] ?? 1));

        // No domain filter means "all domains": parts() keys off null, so an
        // empty query-string value must be normalised before the union is
        // assembled (an empty parts list yields `from () audit`).
        $parts = $this->parts($domain === '' ? null : $domain);
        $where = $this->whereClause($filters);
        $union = implode("\nunion all\n", $parts);

        $bindings = $where['bindings'];

        $countRow = DB::connection($this->connection())
            ->selectOne("select count(*) as total from ({$union}) audit{$where['sql']}", $bindings);

        $total = (int) ($countRow->total ?? 0);

        $rows = DB::connection($this->connection())->select(
            "select * from ({$union}) audit{$where['sql']} order by audit.occurred_at desc limit ? offset ?",
            array_merge($bindings, [$perPage, ($page - 1) * $perPage])
        );

        return [
            'items' => array_map(fn (object $row) => $this->present($row), $rows),
            'meta'  => [
                'current_page' => $page,
                'per_page'     => $perPage,
                'total'        => $total,
                'last_page'    => max(1, (int) ceil($total / $perPage)),
                'domains'      => self::DOMAINS,
            ],
        ];
    }

    /**
     * Single event detail.
     *
     * @return array<string, mixed>
     */
    public function detail(string $domain, string $id): array
    {
        if (!in_array($domain, self::DOMAINS, true)) {
            abort(422, 'Unsupported audit domain.');
        }

        $union = implode("\nunion all\n", $this->parts($domain));

        $row = DB::connection($this->connection())->selectOne(
            "select * from ({$union}) audit where audit.id = ? limit 1",
            [$id]
        );

        if (!$row) {
            abort(404, 'Audit event not found.');
        }

        return ['data' => $this->present($row)];
    }

    /**
     * Domain-filtered union projection. Inner fragments carry no bindings, so
     * every placeholder in the statement belongs to the outer WHERE clause.
     *
     * @return array<int, string>
     */
    private function parts(?string $domain): array
    {
        $parts = [];

        if ($domain === null || $domain === 'financial') {
            $parts[] = <<<SQL
            select p.id::text as id,
                   'financial' as domain,
                   p.action as action,
                   p.subject_type as subject_type,
                   p.subject_id::text as subject_id,
                   p.billing_domain as subject_label,
                   p.actor_user_id::text as actor_id,
                   u.email as actor_email,
                   null::text as previous_values,
                   p.metadata::text as new_values,
                   null::text as reason,
                   p.created_at as occurred_at,
                   'platform_payment_audit_logs' as source
            from platform_payment_audit_logs p
            left join users u on u.id = p.actor_user_id
            SQL;
        }

        if ($domain === null || $domain === 'ecosystem') {
            $parts[] = <<<SQL
            select e.id::text as id,
                   'ecosystem' as domain,
                   e.action as action,
                   e.subject_type as subject_type,
                   e.subject_id::text as subject_id,
                   e.subject_label as subject_label,
                   e.actor_user_id::text as actor_id,
                   coalesce(e.actor_email, u.email) as actor_email,
                   e.previous_values::text as previous_values,
                   e.new_values::text as new_values,
                   e.reason as reason,
                   e.created_at as occurred_at,
                   'platform_ecosystem_audit_logs' as source
            from platform_ecosystem_audit_logs e
            left join users u on u.id = e.actor_user_id
            SQL;
        }

        if ($domain === null || $domain === 'administrator' || $domain === 'settings' || $domain === 'system_operation') {
            $subjectFilter = $domain !== null && $domain !== 'administrator'
                ? " where a.subject_domain = '" . addslashes($domain) . "'"
                : ($domain === 'administrator' ? " where a.subject_domain = 'administrator'" : '');

            $parts[] = <<<SQL
            select a.id::text as id,
                   a.subject_domain as domain,
                   a.action as action,
                   a.subject_type as subject_type,
                   a.subject_id::text as subject_id,
                   a.subject_label as subject_label,
                   a.actor_user_id::text as actor_id,
                   coalesce(a.actor_email, u.email) as actor_email,
                   a.previous_values::text as previous_values,
                   a.new_values::text as new_values,
                   a.reason as reason,
                   a.created_at as occurred_at,
                   'platform_admin_audit_logs' as source
            from platform_admin_audit_logs a
            left join users u on u.id = a.actor_user_id
            {$subjectFilter}
            SQL;
        }

        return $parts;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{sql: string, bindings: array<int, mixed>}
     */
    private function whereClause(array $filters): array
    {
        $fragments = [];
        $bindings = [];

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $fragments[] = "(lower(coalesce(audit.actor_email, '')) like ?
                or lower(coalesce(audit.subject_label, '')) like ?
                or lower(audit.action) like ?
                or lower(coalesce(audit.reason, '')) like ?)";
            $term = '%' . strtolower($search) . '%';
            array_push($bindings, $term, $term, $term, $term);
        }

        $action = (string) ($filters['action'] ?? '');
        if ($action !== '') {
            $fragments[] = 'audit.action = ?';
            $bindings[] = $action;
        }

        $from = (string) ($filters['from'] ?? '');
        if ($from !== '') {
            $fragments[] = 'audit.occurred_at >= ?';
            $bindings[] = $from;
        }

        $to = (string) ($filters['to'] ?? '');
        if ($to !== '') {
            $fragments[] = 'audit.occurred_at <= ?';
            $bindings[] = $to;
        }

        return [
            'sql'      => $fragments ? ' where ' . implode(' and ', $fragments) : '',
            'bindings' => $bindings,
        ];
    }

    /**
     * @param  object  $row
     * @return array<string, mixed>
     */
    private function present(object $row): array
    {
        return [
            'id'              => (string) $row->id,
            'domain'          => $row->domain,
            'action'          => $row->action,
            'subject_type'    => $row->subject_type,
            'subject_id'      => $row->subject_id,
            'subject_label'   => $row->subject_label,
            'actor_id'        => $row->actor_id,
            'actor_email'     => $row->actor_email,
            'previous_values' => $this->stripSensitive($row->previous_values),
            'new_values'      => $this->stripSensitive($row->new_values),
            'reason'          => $row->reason,
            'occurred_at'     => $this->iso($row->occurred_at),
            'source'          => $row->source,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function stripSensitive(?string $json): ?array
    {
        if ($json === null || $json === '') {
            return null;
        }

        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return null;
        }

        return $this->filter($decoded);
    }

    /**
     * Recursively drop credential-shaped keys.
     *
     * @param  array<array-key, mixed>  $payload
     * @return array<array-key, mixed>
     */
    private function filter(array $payload): array
    {
        $clean = [];

        foreach ($payload as $key => $value) {
            if (is_string($key) && preg_match(self::SENSITIVE_KEY_PATTERN, $key)) {
                continue;
            }

            $clean[$key] = is_array($value) ? $this->filter($value) : $value;
        }

        return $clean;
    }

    private function iso(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof \Carbon\CarbonInterface) {
            return $value->toIso8601String();
        }

        return \Carbon\Carbon::parse((string) $value)->toIso8601String();
    }

    private function connection(): string
    {
        return TenantBootstrap::connectionName();
    }
}
