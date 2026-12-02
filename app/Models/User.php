<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Models\Library\Alert;
use App\Models\Library\Preference;
use App\Models\Library\Saved;
use App\Models\Library\Watch;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Jetstream\HasProfilePhoto;
use Laravel\Jetstream\HasTeams;
use Laravel\Sanctum\HasApiTokens;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Team $currentTeam
 * @property bool $is_platform_operator
 */
/**
 * @property-read Team|null $currentTeam
 */
class User extends Authenticatable
{
    use HasApiTokens;

    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use HasProfilePhoto;
    use HasTeams;
    use Notifiable;
    use TwoFactorAuthenticatable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_recovery_codes',
        'two_factor_secret',
    ];

    /**
     * The accessors to append to the model's array form.
     *
     * @var list<string>
     */
    protected $appends = [
        'profile_photo_url',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'is_platform_operator' => 'boolean',
        'mail_briefings' => 'boolean',
        'mail_alerts' => 'boolean',
    ];

    /**
     * May work inside the team's intelligence layer without managing it: the owner
     * and any member whose role carries the `create` permission (admin, editor).
     * The read-only `viewer` never does. Decided from the team role alone, like
     * administersTeam(), so an API token's abilities do not change it.
     */
    public function contributesTo(?Team $team): bool
    {
        if (! $team || ! $this->belongsToTeam($team)) {
            return false;
        }

        return $this->ownsTeam($team) || in_array('create', $this->teamPermissions($team), true);
    }

    /**
     * Team owner, or a member whose role on the team is 'admin'. Plain members
     * (editor etc.) are read-only across the intelligence layer.
     */
    public function administersTeam(?Team $team): bool
    {
        if (! $team) {
            return false;
        }

        if ($team->user_id === $this->id) {
            return true;
        }

        return $team->users()
            ->where('user_id', $this->id)
            ->wherePivot('role', 'admin')
            ->exists();
    }

    /**
     * Platform operators run the Dot.Analytics deployment itself (global feature
     * flags). This is deliberately unrelated to any team role: owning or
     * administering a team never makes a user an operator. Not mass assignable.
     */
    public function isPlatformOperator(): bool
    {
        return $this->is_platform_operator === true;
    }

    /** @return HasMany<Watch, $this> */
    public function libraryWatches(): HasMany
    {
        return $this->hasMany(Watch::class);
    }

    /** @return HasMany<Saved, $this> */
    public function librarySaved(): HasMany
    {
        return $this->hasMany(Saved::class);
    }

    /** @return HasMany<Alert, $this> */
    public function libraryAlerts(): HasMany
    {
        return $this->hasMany(Alert::class);
    }

    /** @return HasOne<Preference, $this> */
    public function libraryPreference(): HasOne
    {
        return $this->hasOne(Preference::class);
    }

    /**
     * Typed copy of the Jetstream relation (same key and model), so static analysis knows what it returns.
     *
     * @return HasMany<Team, $this>
     */
    public function ownedTeams(): HasMany
    {
        return $this->hasMany(Team::class);
    }
}
