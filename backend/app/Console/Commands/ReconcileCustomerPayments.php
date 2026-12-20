<?php

namespace App\Console\Commands;

use App\Domain\Finance\HistoricalPaymentReview;
use App\Domain\Finance\Journal\JournalPostingService;
use App\Models\Location;
use App\Models\Provider;
use App\Models\Transaction;
use App\Services\TimezoneResolverService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class ReconcileCustomerPayments extends Command
{
    protected $signature = 'finance:reconcile-payments
        {--organization=} {--provider=} {--location=} {--from=} {--to=}
        {--transaction=} {--classification=} {--evidence=}
        {--execute : Post one reviewed source} {--approve-reference= : Exact internal reference}';
    protected $description = 'Review historical customer payments. Read-only unless explicitly approved for one transaction.';

    public function handle(HistoricalPaymentReview $review, JournalPostingService $posting): int
    {
        $write = $this->option('execute');
        $validator = Validator::make($this->options(), [
            'organization'=>'required|uuid', 'provider'=>'required|uuid', 'location'=>'nullable|uuid',
            'from'=>'nullable|date_format:Y-m-d', 'to'=>'nullable|date_format:Y-m-d',
            'transaction'=>[Rule::requiredIf($write || (bool) $this->option('classification')), 'nullable','integer','min:1'],
            'classification'=>[Rule::requiredIf($write),'nullable',Rule::in(HistoricalPaymentReview::EVENTS)],
            'evidence'=>[Rule::requiredIf($write || (bool) $this->option('classification')),'nullable','string','max:500'],
            'approve-reference'=>[Rule::requiredIf($write),'nullable','string'],
        ]);
        if ($validator->fails() || ($this->option('to') && $this->option('from') > $this->option('to'))) {
            $this->error($validator->errors()->first() ?: 'Invalid date range');
            return self::FAILURE;
        }
        $previous = DB::getDefaultConnection();
        try {
            if (!app()->environment('testing')) DB::setDefaultConnection('pgsql_tybuel');
            $report = DB::transaction(function () use ($review, $posting, $write) {
                if (!$write && DB::transactionLevel() === 1) DB::statement('SET TRANSACTION READ ONLY');
                $role = DB::selectOne('select rolname, rolsuper, rolbypassrls from pg_roles where rolname=current_user');
                if ($role->rolname !== 'tybuel_app' || $role->rolsuper || $role->rolbypassrls) {
                    throw new \RuntimeException('Restricted PostgreSQL runtime role required');
                }
                $org = $this->option('organization');
                DB::selectOne("select set_config('app.current_organization_id', ?, true)", [$org]);
                $provider = Provider::where('organization_id', $org)->findOrFail($this->option('provider'));
                $location = $this->option('location')
                    ? Location::where('provider_id', $provider->id)->findOrFail($this->option('location')) : null;
                $zone = app(TimezoneResolverService::class)->resolveBusinessTimezoneForContext($provider, $location);
                $query = Transaction::where('provider_id', $provider->id)->atLocation($location?->id);
                if ($this->option('transaction')) $query->whereKey($this->option('transaction'));
                if ($from = $this->option('from')) {
                    $query->whereRaw('coalesce(paid_at, created_at) >= ?', [CarbonImmutable::parse($from, $zone)->utc()]);
                }
                if ($to = $this->option('to')) {
                    $query->whereRaw('coalesce(paid_at, created_at) < ?', [CarbonImmutable::parse($to, $zone)->addDay()->utc()]);
                }
                if ($write) {
                    $key = 'reconcile:'.$provider->id.':'.$this->option('transaction');
                    if (!DB::selectOne('select pg_try_advisory_xact_lock(hashtextextended(?, 0)) as acquired', [$key])->acquired) {
                        throw new \RuntimeException('Reconciliation already in progress');
                    }
                    $query->lock('for update nowait');
                }
                $report = ['mode'=>$write ? 'execute' : 'dry-run', 'organization'=>$org, 'provider'=>$provider->id,
                    'location'=>$location?->id, 'timezone'=>$zone, 'from'=>$this->option('from'), 'to'=>$this->option('to'),
                    'examined'=>0, 'counts'=>array_fill_keys(['reconciled','eligible','ambiguous','inconsistent','skipped','posted'],0),
                    'amounts'=>[], 'records'=>[]];
                foreach ($query->lazyById(100) as $source) {
                    if ($write && !hash_equals((string) $source->internal_reference, $this->option('approve-reference'))) {
                        throw new \RuntimeException('Source approval mismatch');
                    }
                    $result = $review->inspect($source, $this->option('classification'));
                    $branch = $source->booking_id ? $source->booking()->where('provider_id',$provider->id)->value('location_id')
                        : ($source->metadata['location_id'] ?? null);
                    if ($write && $result['state'] === 'eligible') {
                        $posting->reconcile($source, $result['event'], [
                            'organization_id'=>$org, 'provider_id'=>$provider->id, 'event'=>$result['event'],
                            'location_id'=>$branch,
                            'executed_at'=>now()->toIso8601String(), 'evidence'=>$this->option('evidence'),
                            'source_reference'=>$source->internal_reference,
                        ]);
                        $result = $review->inspect($source);
                        if ($result['state'] !== 'reconciled') throw new \RuntimeException('Journal validation failed');
                        $result['state'] = 'posted';
                    }
                    $state = $result['state'];
                    if ($write && !in_array($state, ['posted','reconciled'], true)) {
                        throw new \RuntimeException($result['reason']);
                    }
                    $report['examined']++;
                    $report['counts'][$state]++;
                    $report['records'][] = $result + ['id'=>$source->id,'reference'=>$source->internal_reference,
                        'type'=>$source->type,'status'=>$source->status,'paid_at'=>$source->paid_at?->toIso8601String(),
                        'location'=>$branch,
                        'currency'=>$source->currency,'gross'=>$source->gross_amount];
                    if ($source->currency && $source->gross_amount !== null) {
                        $key = $state.'/'.$source->type;
                        $report['amounts'][$source->currency][$key] = ($report['amounts'][$source->currency][$key] ?? 0)
                            + (int) str_replace('.', '', $source->gross_amount);
                    }
                }
                if ($this->option('transaction') && !$report['examined']) throw new \RuntimeException('Source outside scope');
                foreach ($report['amounts'] as $currency => $groups) {
                    foreach ($groups as $key => $cents) {
                        $report['amounts'][$currency][$key] = ($cents < 0 ? '-' : '').intdiv(abs($cents), 100).'.'.sprintf('%02d', abs($cents)%100);
                    }
                }
                return $report;
            });
            $this->line(json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        } finally {
            DB::setDefaultConnection($previous);
        }
    }
}
