<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates the MCP endpoint with one static bearer token and acts as the
 * configured account. The account must still be on the sign-in allowlist, so
 * removing it there also shuts the MCP endpoint.
 */
class EnsureMcpBearerToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $configuredToken = (string) config('access.mcp_bearer_token');
        $providedToken = $request->bearerToken();
        $allowedEmails = (array) config('access.auth_allowlist', []);
        $owner = (string) config('access.mcp_user_email');

        if ($configuredToken === '' || $owner === '' || ! is_string($providedToken) || ! hash_equals($configuredToken, $providedToken) || ! in_array($owner, $allowedEmails, true)) {
            return response()->json(['message' => 'Unauthorized.'], 401);
        }

        $user = User::query()->whereRaw('lower(email) = ?', [$owner])->first();
        if (! $user) {
            return response()->json(['message' => 'Unauthorized.'], 401);
        }

        $request->setUserResolver(static fn (): User => $user);
        $auth = Auth::getFacadeRoot();
        $previousResolver = $auth->userResolver();
        $auth->resolveUsersUsing(static fn (): User => $user);

        try {
            return $next($request);
        } finally {
            $auth->resolveUsersUsing($previousResolver);
        }
    }
}
