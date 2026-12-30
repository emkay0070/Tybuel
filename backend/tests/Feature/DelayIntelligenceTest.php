<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingActivity;
use App\Services\DelayIntelligenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DelayIntelligenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_wait_records_decision_without_changing_reservation(): void
    {
        $booking = Booking::factory()->create();
        $before = [
            'date' => $booking->date?->toDateString(), 'time' => $booking->time,
            'specialist_id' => $booking->specialist_id, 'location_id' => $booking->location_id,
            'status' => $booking->status,
        ];

        $first = app(DelayIntelligenceService::class)->wait($booking, 'customer', (string) $booking->customer_id, 'Please keep my preferred professional.');
        $second = app(DelayIntelligenceService::class)->wait($booking, 'customer', (string) $booking->customer_id, 'Please keep my preferred professional.');

        $this->assertSame($first->id, $second->id);
        $this->assertSame('wait', $first->data['decision']);
        $this->assertSame('open', $first->data['state']);
        $fresh = $booking->fresh();
        $this->assertSame($before, [
            'date' => $fresh->date?->toDateString(), 'time' => $fresh->time,
            'specialist_id' => $fresh->specialist_id, 'location_id' => $fresh->location_id,
            'status' => $fresh->status,
        ]);
        $this->assertSame(1, BookingActivity::where('booking_id', $booking->id)->where('type', 'delay_resolution_decided')->count());
    }

    public function test_options_fail_closed_without_a_persisted_historical_interval(): void
    {
        $booking = Booking::factory()->create();

        $options = app(DelayIntelligenceService::class)->options($booking, true);

        $this->assertTrue($options['uncertain']);
        $this->assertSame([], $options['switch_professionals']);
        $this->assertSame([], $options['reschedule_slots']);
    }
}
