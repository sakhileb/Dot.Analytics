<?php

namespace App\Livewire\Concerns;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Every button that spends AI budget is limited per person, like the API's analytics-ai limiter: the monthly budget
 * alone let one person burn a team's month in a few minutes of clicking (EA-1, S-10).
 */
trait ThrottlesAiActions
{
    public const AI_ACTIONS_PER_MINUTE = 10;

    protected function allowAiAction(string $errorField): bool
    {
        $key = 'livewire-ai:'.Auth::id();

        if (RateLimiter::tooManyAttempts($key, self::AI_ACTIONS_PER_MINUTE)) {
            $message = 'That is a lot of requests in a minute. Try again in '.RateLimiter::availableIn($key).' seconds.';

            // Panels with a notice line show it there; the others show it under the field.
            property_exists($this, 'notice') ? $this->notice = $message : $this->addError($errorField, $message);

            return false;
        }

        RateLimiter::hit($key, 60);

        return true;
    }
}
