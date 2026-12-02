<?php

namespace App\Http\Controllers\Me;

use App\Http\Controllers\Controller;
use App\Models\AnalyticsDashboard;
use App\Models\AnalyticsReport;
use App\Models\AuditLog;
use App\Models\Library\Preference;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class PreferenceController extends Controller
{
    public function show(Request $request): View
    {
        return view('me.preferences', [
            'digest' => $request->user()->libraryPreference?->digest ?? 'off',
            'mailBriefings' => (bool) $request->user()->mail_briefings,
            'mailAlerts' => (bool) $request->user()->mail_alerts,
        ]);
    }

    /** Whether company briefings and critical alerts also arrive by email. The in-app copy always exists (EA-2, E-04). */
    public function updateMail(Request $request): RedirectResponse
    {
        $request->user()->forceFill([
            'mail_briefings' => $request->boolean('mail_briefings'),
            'mail_alerts' => $request->boolean('mail_alerts'),
        ])->save();

        return redirect()->route('me.preferences')->with('status', 'Your email choices are saved. Everything still appears in the bell.');
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate(['digest' => ['required', 'in:'.implode(',', Preference::DIGESTS)]]);
        $pref = Preference::firstOrCreate(['user_id' => $request->user()->id], ['last_scan_at' => now()->subDays(7)]);
        $pref->update(['digest' => $data['digest']] + ($data['digest'] !== 'off' && $pref->digest === 'off' ? ['last_digest_at' => now()] : []));

        return redirect()->route('me.preferences')->with('status', $data['digest'] === 'off' ? 'The email digest is off.' : 'You will get the '.$data['digest'].' digest, and only when there is something to say.');
    }

    /**
     * Everything Dot.Analytics holds about the person, in one file: the account, where they belong, their sign-in
     * records, what they wrote, what we sent them and their library (POPIA s23; EA-1, D-06). Company figures are the
     * company's, not the person's, and stay out.
     */
    public function export(Request $request): JsonResponse
    {
        $user = $request->user();
        $sessions = config('session.driver') === 'database'
            ? DB::connection(config('session.connection'))->table(config('session.table', 'sessions'))->where('user_id', $user->id)->get(['ip_address', 'user_agent', 'last_activity'])
            : [];

        return response()->json([
            'exported_at' => now()->toIso8601String(),
            'account' => [
                'name' => $user->name,
                'email' => $user->email,
                'infodot_user_uuid' => $user->infodot_user_uuid,
                'two_factor_enabled' => filled($user->two_factor_confirmed_at ?? null),
                'created_at' => $user->created_at?->toIso8601String(),
            ],
            'companies' => $user->allTeams()->map(fn ($team) => [
                'name' => $team->name,
                'role' => $user->ownsTeam($team) ? 'owner' : $user->teamRole($team)?->key,
            ])->values(),
            'invitations' => DB::table('team_invitations')->where('email', $user->email)->get(['role', 'created_at']),
            'sign_in_sessions' => $sessions,
            'activity_log' => AuditLog::withoutGlobalScopes()->where('user_id', $user->id)->get(['event', 'auditable_type', 'ip_address', 'user_agent', 'occurred_at']),
            'notifications' => $user->notifications()->get(['type', 'data', 'created_at', 'read_at']),
            'reports_written' => AnalyticsReport::withoutGlobalScopes()->where('user_id', $user->id)->get(['title', 'type', 'created_at']),
            'dashboards_written' => AnalyticsDashboard::withoutGlobalScopes()->where('user_id', $user->id)->get(['title', 'created_at']),
            'library' => [
                'preferences' => $user->libraryPreference?->only(['digest', 'last_digest_at']),
                'watching' => $user->libraryWatches()->get(['kind', 'key', 'place', 'created_at']),
                'saved' => $user->librarySaved()->get(['kind', 'ref', 'title', 'created_at']),
                'alerts' => $user->libraryAlerts()->get(['kind', 'title', 'detail', 'href', 'created_at', 'read_at']),
            ],
        ], 200, ['Content-Disposition' => 'attachment; filename="my-dot-analytics-data.json"'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    /** Deletes what the library keeps about the person. The account itself belongs to InfoDot and is not touched. */
    public function erase(Request $request): RedirectResponse
    {
        $request->validate(['confirm' => ['required', 'in:erase']]);
        $user = $request->user();

        $user->libraryWatches()->delete();
        $user->librarySaved()->delete();
        $user->libraryAlerts()->delete();
        $user->libraryPreference()->delete();

        return redirect()->route('me.home')->with('status', 'Everything the library kept about you is deleted.');
    }

    /** The mail client's one-click unsubscribe (RFC 8058). Same effect as the link, answered without a page. */
    public function stopOneClick(Request $request, User $user): Response
    {
        Preference::where('user_id', $user->id)->update(['digest' => 'off']);

        return response()->noContent();
    }

    /** From the link in an email. Idempotent, and says what happened. */
    public function stop(Request $request, User $user): View
    {
        Preference::where('user_id', $user->id)->update(['digest' => 'off']);

        return view('me.stopped');
    }
}
