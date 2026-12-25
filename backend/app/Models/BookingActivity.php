<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BookingActivity extends Model
{
    protected $fillable = [
        'booking_id',
        'type',
        'title',
        'description',
        'data',
        'actor_id',
        'actor_type',
    ];

    protected $casts = [
        'data' => 'array',
    ];

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function scopeForBooking($query, $bookingId)
    {
        return $query->where('booking_id', $bookingId);
    }

    public function scopeChronological($query)
    {
        return $query->orderBy('created_at', 'asc');
    }

    /**
     * Record a significant lifecycle change (reschedule / reassignment /
     * location move) that is applied through a canonical mutation path but is
     * not a status transition.
     *
     * Status changes, cancellations and no-shows are already captured by
     * BookingService::applyStatus(). This fills the remaining scheduling gaps
     * using the same activity store — it is not a separate history engine.
     * Values are copied verbatim from the booking before and after the mutation;
     * nothing is inferred, and no entry is written when nothing changed.
     *
     * @param  array<string, mixed>  $before  Significant fields captured before the mutation.
     */
    public static function recordLifecycleChange(
        Booking $booking,
        array $before,
        ?string $actorType = 'staff',
        ?string $actorId = null,
    ): ?self {
        $after = [
            'date' => $booking->date?->toDateString(),
            'time' => $booking->time,
            'specialist_id' => $booking->specialist_id,
            'location_id' => $booking->location_id,
        ];

        $changes = [];
        foreach ($after as $field => $newValue) {
            if (($before[$field] ?? null) !== $newValue) {
                $changes[$field] = ['from' => $before[$field] ?? null, 'to' => $newValue];
            }
        }

        if ($changes === []) {
            return null;
        }

        $rescheduled = array_key_exists('date', $changes) || array_key_exists('time', $changes);
        $reassigned = array_key_exists('specialist_id', $changes);

        return self::create([
            'booking_id' => $booking->id,
            'type' => $rescheduled ? 'booking_rescheduled' : 'booking_updated',
            'title' => $rescheduled
                ? 'Appointment rescheduled'
                : ($reassigned ? 'Professional reassigned' : 'Appointment details updated'),
            'description' => $rescheduled
                ? 'The appointment date or time was changed through the booking lifecycle.'
                : ($reassigned
                    ? 'A different professional was assigned to the appointment.'
                    : 'The appointment details were updated.'),
            'data' => ['changes' => $changes],
            'actor_type' => $actorType,
            'actor_id' => $actorId,
        ]);
    }
}
