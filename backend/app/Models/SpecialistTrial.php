<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SpecialistTrial extends Model
{
    use HasUuids;

    protected $fillable = [
        'specialist_id',
        'plan_id',
        'specialist_subscription_id',
        'started_at',
        'trial_ends_at',
    ];

    protected $casts = [
        'started_at'    => 'datetime',
        'trial_ends_at' => 'datetime',
    ];

    public function specialist(): BelongsTo
    {
        return $this->belongsTo(Specialist::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function specialistSubscription(): BelongsTo
    {
        return $this->belongsTo(SpecialistSubscription::class);
    }
}
