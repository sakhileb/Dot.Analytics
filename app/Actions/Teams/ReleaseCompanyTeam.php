<?php

namespace App\Actions\Teams;

use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * A company's data belongs to the company, not to whoever happens to own its team here. When that owner leaves (InfoDot
 * removed them, or they deleted their own account) an admin takes over. With nobody to take over the company is
 * suspended: its data is kept and nobody can read it until someone InfoDot lists as owner or admin signs in. Nothing is
 * ever deleted on this path.
 */
class ReleaseCompanyTeam
{
    public function release(Team $team, User $leaving): void
    {
        $heirId = $team->users()
            ->wherePivot('role', 'admin')
            ->whereKeyNot($leaving->id)
            ->orderBy('users.id')
            ->value('users.id');
        $heir = $heirId !== null ? User::find($heirId) : null;

        if ($heir !== null) {
            $this->handOver($team, $heir, keepPrevious: false);
        } else {
            $team->forceFill(['suspended_at' => now()])->save();
            Log::critical('A company has no owner left and was suspended.', ['team_id' => $team->id]);
        }

        if ($leaving->current_team_id === $team->id) {
            $leaving->forceFill(['current_team_id' => null])->save();
        }
    }

    public function handOver(Team $team, User $next, bool $keepPrevious): void
    {
        $previous = $team->user_id;

        $team->users()->detach($next->id);
        $team->forceFill(['user_id' => $next->id, 'suspended_at' => null])->save();

        if ($keepPrevious) {
            $team->users()->syncWithoutDetaching([$previous => ['role' => 'admin']]);
        }
    }

    /**
     * A company team mirrors an InfoDot business, or is shared with other people. A personal team holds one person's own
     * workspace and goes with them.
     */
    public static function isCompanyTeam(Team $team): bool
    {
        return filled($team->infodot_team_uuid) || ! $team->personal_team;
    }
}
