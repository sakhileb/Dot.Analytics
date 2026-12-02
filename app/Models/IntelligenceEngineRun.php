<?php

namespace App\Models;

use App\Models\Concerns\HasTeamScope;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $team_id
 * @property string $engine
 * @property string|null $run_key One queued run across its retries (RunIntelligenceEngineJob)
 * @property array|null $ai_candidates The model's parsed answer, kept only until the run finishes
 * @property string $status running|completed|skipped|no_data|failed
 * @property string|null $status_reason
 * @property array|null $provenance
 * @property array|null $platforms_consumed
 * @property int $insights_generated
 * @property int $metrics_computed
 * @property Carbon|null $started_at
 * @property Carbon|null $completed_at
 */
class IntelligenceEngineRun extends Model
{
    use HasTeamScope;

    protected $fillable = [
        'team_id', 'engine', 'status', 'platforms_consumed',
        'insights_generated', 'metrics_computed', 'started_at', 'completed_at',
        'status_reason', 'provenance', 'run_key', 'ai_candidates',
    ];

    protected $casts = [
        'platforms_consumed' => 'array',
        'provenance' => 'array',
        'ai_candidates' => 'array',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function durationSeconds(): ?int
    {
        if ($this->started_at && $this->completed_at) {
            return $this->started_at->diffInSeconds($this->completed_at);
        }

        return null;
    }
}
