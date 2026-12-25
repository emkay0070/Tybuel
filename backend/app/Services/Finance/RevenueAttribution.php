<?php

namespace App\Services\Finance;

use App\Domain\Finance\Journal\JournalPostingService;
use App\Models\{Booking, Service, Transaction};
use Brick\Math\BigInteger;

/** Partition signed provider revenue, never receipts, expense or payable entries. */
final class RevenueAttribution
{
    /** Largest remainder with stable input order for ties. */
    public function split(int $amount, array $weights): array
    {
        $total = array_sum($weights);
        if (!$total) return [];
        $shares = $remainders = [];
        foreach ($weights as $i => $weight) {
            [$whole, $fraction] = BigInteger::of(abs($amount))->multipliedBy($weight)->quotientAndRemainder($total);
            $shares[$i] = $whole->toInt();
            $remainders[$i] = $fraction->toInt();
        }
        arsort($remainders);
        $left = abs($amount) - array_sum($shares);
        foreach (array_slice(array_keys($remainders), 0, $left) as $i) ++$shares[$i];
        return $amount < 0 ? array_map(fn ($v) => -$v, $shares) : $shares;
    }

    public function summarize(string $provider, ?string $location, string $currency, array $sources, int $gross): array
    {
        $query = Transaction::where('provider_id',$provider)->atLocation($location)
            ->where('currency',$currency)->whereIn('status',['completed','paid']);
        $payments = (clone $query)->whereIn('id',array_keys($sources[Transaction::class] ?? []))->get()->keyBy('id');
        $originalIds = $payments->where('type','refund')->pluck('metadata.original_transaction_id')
            ->filter(fn ($id) => ctype_digit((string)$id));
        $originals = $query->where('type','payment')->whereIn('id',$originalIds)->get()->keyBy('id');
        $amounts = $sources[JournalPostingService::ADVANCE_RELEASE] ?? [];
        $sales = [];
        foreach ($payments as $payment) {
            $value = $sources[Transaction::class][$payment->id];
            if ($payment->booking_id) {
                $id = $payment->booking_id;
                $amounts[$id] = ($amounts[$id] ?? 0) + $value;
                continue;
            }
            $sale = $payment->type === 'refund'
                ? $originals->get($payment->metadata['original_transaction_id'] ?? null) : $payment;
            if (!$sale || $sale->booking_id || ($sale->metadata['manual_event'] ?? null) !== 'walk_in_sale'
                || ($sale->metadata['location_id'] ?? null) !== ($payment->metadata['location_id'] ?? null)) continue;
            $sales[$sale->id]['source'] = $sale;
            $sales[$sale->id]['amount'] = ($sales[$sale->id]['amount'] ?? 0) + $value;
        }

        $groups = ['services'=>[], 'performers'=>[]];
        foreach ($sales as $sale) {
            $source = $sale['source'];
            $lines = $source->metadata['service_lines'] ?? [];
            if (!is_array($lines) || !$lines || array_sum(array_column($lines,'amount')) !== FinanceAnalyticsService::cents($source->gross_amount)) continue;
            $this->allocate($groups, $lines, $sale['amount'], $provider, $source->metadata['location_id'] ?? null, $currency);
        }
        $bookings = Booking::where('provider_id',$provider)->where('status','completed')
            ->when($location, fn ($q) => $q->where('location_id',$location))
            ->whereIn('id', array_keys($amounts))->with('bookingServices')->get();
        $historicalIds = Service::where('provider_id',$provider)
            ->whereIn('id',$bookings->pluck('service_id')->filter())->pluck('id')->flip();
        foreach ($bookings as $booking) {
            $snapshot = $booking->payment_snapshot;
            if (($snapshot['currency'] ?? $currency) !== $currency) continue;
            $pivots = $booking->bookingServices;
            $deliveredPivots = $pivots;
            $partialDelivery = false;

            // PSI-04: Partial-delivery awareness only applies when the booking
            // actually has service-session rows. Legacy bookings without rows
            // keep the original attribution behavior unchanged.
            if ($pivots->isNotEmpty()) {
                // Never recognize undelivered services as revenue: skip only
                // when every line is cancelled (nothing was delivered).
                if ($pivots->every(fn ($p) => in_array($p->session_status,['cancelled','canceled','void'],true))) continue;
                $deliveredPivots = $pivots->reject(fn ($p) => in_array($p->session_status,['cancelled','canceled','void'],true));
                $partialDelivery = $deliveredPivots->count() < $pivots->count();
            }

            $ids = $deliveredPivots->pluck('service_id')->push($booking->service_id)->filter()->unique();
            $lines = $snapshot['service_lines'] ?? [];

            // Restrict snapshot lines to delivered services so cancelled
            // lines never receive revenue attribution (partial delivery only).
            if ($partialDelivery) {
                if (!$lines) continue;
                $deliveredServiceIds = $deliveredPivots->pluck('service_id')->filter()->unique()->all();
                $lines = array_values(array_filter($lines, fn($line) => in_array($line['service_id'] ?? null, $deliveredServiceIds)));
                if (empty($lines)) continue;
            }

            $performer = array_key_exists('delivered_by', $snapshot ?? []) ? $snapshot['delivered_by'] :
                app(ServiceLines::class)->performer($provider,$booking->location_id,$booking->staff_id,$booking->specialist_id);
            if (!$lines && $ids->count() === 1 && $historicalIds->has($booking->service_id)) {
                // Identity only. Never use the current price or name as a historical snapshot.
                $lines = [['service_id'=>$booking->service_id,'name'=>'Service '.substr($booking->service_id,-8),
                    'amount'=>1,'currency'=>$currency,'provider_id'=>$provider,'location_id'=>$booking->location_id]];
            }
            if ($lines && array_diff(array_column($lines,'service_id'),$ids->all())) continue;
            if (!$partialDelivery && $lines && array_diff($ids->all(),array_column($lines,'service_id'))) continue;
            $value = $amounts[$booking->id] ?? 0;
            // Proportionally reduce attributed value for undelivered services
            // so a cancelled line never contributes revenue.
            if ($partialDelivery) {
                $totalAmount = array_sum(array_column($snapshot['service_lines'], 'amount'));
                $deliveredAmount = array_sum(array_column($lines, 'amount'));
                if ($totalAmount > 0 && $deliveredAmount < $totalAmount) {
                    $value = (int) round($value * ($deliveredAmount / $totalAmount));
                }
            }
            if (!$lines) {
                if ($performer) $this->add($groups['performers'],$performer,$value);
                continue;
            }
            foreach ($lines as &$line) $line['performer'] = $performer;
            unset($line);
            $this->allocate($groups,$lines,$value,$provider,$booking->location_id,$currency);
        }

        $result = [];
        foreach ($groups as $dimension=>$rows) {
            $attributed = array_sum(array_column($rows,'cents'));
            $items = array_values(array_map(function ($row) {
                $row['revenue'] = $row['cents']/100;
                unset($row['cents']);
                return $row;
            }, $rows));
            $result[$dimension] = ['attributed'=>$attributed/100,'unattributed'=>($gross-$attributed)/100,'items'=>$items];
        }
        return $result;
    }

    private function allocate(array &$groups, array $lines, int $amount, string $provider, ?string $location, string $currency): void
    {
        foreach ($lines as $line) {
            if (!isset($line['provider_id'], $line['service_id'], $line['name'], $line['currency'], $line['amount'])
                || !is_int($line['amount']) || !array_key_exists('location_id', $line)
                || $line['provider_id'] !== $provider || $line['location_id'] !== $location ||
                $line['currency'] !== $currency || $line['amount'] < 0) return;
        }
        $shares = $this->split($amount,array_column($lines,'amount'));
        $seen = [];
        foreach ($shares as $index=>$part) {
            $line = $lines[$index];
            foreach (['services'=>['kind'=>'service','id'=>$line['service_id'],'name'=>$line['name']],
                      'performers'=>$line['performer'] ?? null] as $dimension=>$identity) {
                if (!$identity) continue;
                $key = $identity['kind'].':'.$identity['id'];
                $this->add($groups[$dimension],$identity,$part,!isset($seen[$key]));
                $seen[$key] = true;
            }
        }
    }

    private function add(array &$rows, array $identity, int $amount, bool $count = true): void
    {
        $key = $identity['kind'].':'.$identity['id'];
        $rows[$key] ??= ['id'=>$identity['id'],'kind'=>$identity['kind'],'name'=>$identity['name'],'cents'=>0,'sources'=>0];
        $rows[$key]['cents'] += $amount;
        if ($count) ++$rows[$key]['sources'];
    }
}
