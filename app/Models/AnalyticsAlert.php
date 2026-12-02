<?php

namespace App\Models;

use App\Models\Concerns\HasTeamScope;
use App\Models\Concerns\SearchesWithinTeam;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AnalyticsAlert extends Model
{
    use HasFactory, HasTeamScope, SearchesWithinTeam;

    protected $table = 'analytics_alerts';

    protected $fillable = [
        'team_id', 'metric_definition_id', 'title', 'description',
        'severity', 'status', 'context', 'dedupe_key', 'triggered_at', 'resolved_at',
    ];

    protected $casts = [
        'context' => 'array',
        'triggered_at' => 'datetime',
        'resolved_at' => 'datetime',
    ];

    public function toSearchableArray(): array
    {
        return [
            'title' => $this->title,
            'description' => $this->description,
        ];
    }

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * @return BelongsTo<MetricDefinition, $this>
     */
    public function metricDefinition(): BelongsTo
    {
        return $this->belongsTo(MetricDefinition::class);
    }

    public function isOpen(): bool
    {
        return $this->status === 'open';
    }
}
