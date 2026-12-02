<?php

namespace App\Models;

use Database\Factories\TeamFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Laravel\Jetstream\Events\TeamCreated;
use Laravel\Jetstream\Events\TeamDeleted;
use Laravel\Jetstream\Events\TeamUpdated;
use Laravel\Jetstream\Team as JetstreamTeam;

/**
 * @property int $id
 * @property string $name
 * @property bool $personal_team
 * @property string $currency
 * @property string $locale
 * @property string $timezone
 * @property string|null $industry
 */
class Team extends JetstreamTeam
{
    /** @use HasFactory<TeamFactory> */
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'personal_team',
        'currency',
        'locale',
        'timezone',
        'industry',
    ];

    /**
     * The event map for the model.
     *
     * @var array<string, class-string>
     */
    protected $dispatchesEvents = [
        'created' => TeamCreated::class,
        'updated' => TeamUpdated::class,
        'deleted' => TeamDeleted::class,
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'personal_team' => 'boolean',
    ];

    /**
     * @return HasMany<DataSource, $this>
     */
    public function dataSources(): HasMany
    {
        return $this->hasMany(DataSource::class);
    }

    /**
     * @return HasMany<AnalyticsAlert, $this>
     */
    public function alerts(): HasMany
    {
        return $this->hasMany(AnalyticsAlert::class);
    }

    /**
     * @return HasMany<Recommendation, $this>
     */
    public function recommendations(): HasMany
    {
        return $this->hasMany(Recommendation::class);
    }

    /**
     * @return HasMany<AnalyticsDashboard, $this>
     */
    public function dashboards(): HasMany
    {
        return $this->hasMany(AnalyticsDashboard::class);
    }

    /**
     * @return HasOne<BusinessDnaProfile, $this>
     */
    public function businessDna(): HasOne
    {
        return $this->hasOne(BusinessDnaProfile::class);
    }

    /**
     * @return HasMany<CrossPlatformInsight, $this>
     */
    public function crossPlatformInsights(): HasMany
    {
        return $this->hasMany(CrossPlatformInsight::class);
    }

    /**
     * @return HasMany<IntelligenceEngineRun, $this>
     */
    public function intelligenceEngineRuns(): HasMany
    {
        return $this->hasMany(IntelligenceEngineRun::class);
    }

    /**
     * Typed copies of the Jetstream relations (same keys and models), so static analysis knows what they return.
     *
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return HasMany<TeamInvitation, $this>
     */
    public function teamInvitations(): HasMany
    {
        return $this->hasMany(TeamInvitation::class);
    }
}
