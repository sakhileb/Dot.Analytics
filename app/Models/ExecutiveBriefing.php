<?php

namespace App\Models;

use App\Models\Concerns\HasTeamScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $team_id
 * @property string $period
 * @property string $period_date
 * @property string $status generating|ready|unavailable
 * @property string|null $status_reason
 * @property array|null $provenance
 * @property string|null $summary
 * @property array|null $highlights
 * @property array|null $risks
 * @property array|null $recommendations
 * @property array|null $kpis
 * @property array|null $engines_consulted
 * @property int $insight_count
 */
class ExecutiveBriefing extends Model
{
    use HasFactory, HasTeamScope;

    protected $fillable = [
        'team_id', 'period', 'period_date', 'status', 'summary',
        'highlights', 'risks', 'recommendations', 'kpis',
        'engines_consulted', 'insight_count', 'status_reason', 'provenance',
    ];

    protected $casts = [
        'highlights' => 'array',
        'risks' => 'array',
        'recommendations' => 'array',
        'kpis' => 'array',
        'engines_consulted' => 'array',
        'provenance' => 'array',
    ];

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function isReady(): bool
    {
        return $this->status === 'ready';
    }

    /** No briefing was produced (no provider / no real data); nothing here may be shown as one. */
    public function isUnavailable(): bool
    {
        return $this->status === 'unavailable';
    }
}
