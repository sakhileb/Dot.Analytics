<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * An API token may only do what it was issued for (EA-1, S-04). A browser session carries no token and is judged by the
 * team role inside the controller, as before.
 */
class TokenCan
{
    public static function to(string $ability): string
    {
        return self::class.':'.$ability;
    }

    public function handle(Request $request, Closure $next, string $ability): Response
    {
        $user = $request->user();
        $token = $user && method_exists($user, 'currentAccessToken') ? $user->currentAccessToken() : null;

        if ($token instanceof PersonalAccessToken && ! $token->can($ability)) {
            return response()->json(['message' => 'This API token is not allowed to do that.'], 403);
        }

        return $next($request);
    }
}
