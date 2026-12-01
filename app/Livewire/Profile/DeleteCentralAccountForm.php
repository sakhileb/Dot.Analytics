<?php

namespace App\Livewire\Profile;

use App\Http\Middleware\ReverifyWithInfoDot;
use App\Support\CentralSignIn;
use Illuminate\Support\Facades\Auth;
use Laravel\Jetstream\Contracts\DeletesUsers;
use Livewire\Component;

/**
 * Account deletion for people who sign in through InfoDot (EA-1, D-05). They have no password here, so the proof is a
 * fresh InfoDot sign-in: within the last ten minutes, or they are sent through InfoDot again and come back here.
 */
class DeleteCentralAccountForm extends Component
{
    public const FRESH_SECONDS = 600;

    public bool $confirming = false;

    public string $confirmation = '';

    public function freshlySignedIn(): bool
    {
        $at = (int) session(ReverifyWithInfoDot::VERIFIED_AT, 0);

        return $at > 0 && now()->getTimestamp() - $at <= self::FRESH_SECONDS;
    }

    public function reauthenticate()
    {
        Auth::guard('web')->logout();
        session()->invalidate();
        session()->regenerateToken();
        session()->put('url.intended', route('profile.show'));

        return redirect()->to(CentralSignIn::login());
    }

    public function deleteAccount(DeletesUsers $deleter)
    {
        if (! $this->freshlySignedIn()) {
            $this->addError('confirmation', __('Sign in with InfoDot again first: it has been more than ten minutes.'));

            return null;
        }

        if (trim($this->confirmation) !== 'DELETE') {
            $this->addError('confirmation', __('Type DELETE to confirm.'));

            return null;
        }

        $user = Auth::user();
        $deleter->delete($user->fresh());

        Auth::guard('web')->logout();
        session()->invalidate();
        session()->regenerateToken();

        return redirect('/');
    }

    public function render()
    {
        return view('profile.delete-central-account-form');
    }
}
