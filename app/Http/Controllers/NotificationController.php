<?php

namespace App\Http\Controllers;

use App\Models\Team;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Where a notification's link lands (EA-2, E-06 / E-08). A person on several companies' teams is switched to the
 * company the notification is about, after checking they still belong to it, so the alert is never hidden behind
 * another company's dashboard. Opening one from the bell marks it read on the server, where a navigation cannot cut
 * the request short.
 */
class NotificationController extends Controller
{
    public function open(Request $request, string $notification): RedirectResponse
    {
        $user = $request->user();
        $found = $user->notifications()->whereKey($notification)->first();

        if ($found === null) {
            return redirect()->route('dashboard');
        }

        $found->markAsRead();
        $this->enter($user, (int) ($found->data['team_id'] ?? 0));

        return redirect()->to($this->safe((string) ($found->data['url'] ?? '')));
    }

    /** The link in a notification email: the company it is about, then its dashboard. */
    public function team(Request $request, Team $team): RedirectResponse
    {
        $this->enter($request->user(), $team->id);

        return redirect()->route('dashboard');
    }

    private function enter($user, int $teamId): void
    {
        $team = $teamId > 0 ? Team::find($teamId) : null;

        if ($team !== null && $user->belongsToTeam($team) && $user->current_team_id !== $team->id) {
            $user->switchTeam($team);
        }
    }

    /** Only this app's own addresses: a stored payload never becomes an open redirect. */
    private function safe(string $url): string
    {
        $own = rtrim((string) config('app.url'), '/');

        return $url !== '' && ($url === $own || str_starts_with($url, $own.'/')) ? $url : route('dashboard');
    }
}
