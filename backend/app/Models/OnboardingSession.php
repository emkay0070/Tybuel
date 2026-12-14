<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OnboardingSession extends Model
{
    protected $fillable = [
        'user_id',
        'current_step',
        'current_scene',
        'draft_data',
        'completed',
    ];

    protected $casts = [
        'draft_data' => 'array',
        'completed' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function updateDraft(string $step, array $data): void
    {
        $currentData = $this->draft_data ?? [];
        $currentData[$step] = $data;

        $this->update([
            'draft_data' => $currentData,
            'current_step' => $step,
        ]);
    }

    /**
     * Record the canonical scene the wizard is currently on so a refresh can
     * resume at the same scene. Never touches draft_data: the scene is a
     * navigation cursor, not a draft step.
     */
    public function setScene(string $scene): void
    {
        if ($this->current_scene === $scene) {
            return;
        }

        $this->update(['current_scene' => $scene]);
    }
}
