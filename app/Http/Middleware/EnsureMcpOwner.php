<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Laravel\Mcp\Server\Registrar;
use Laravel\Passport\AccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs after auth:api. Only the account named in MCP_USER_EMAIL may use the MCP server, with a token it
 * approved for MCP use, and only while that account is still on the sign-in allowlist, so removing it
 * there also shuts the MCP endpoint.
 *
 * It accepts only an OAuth access token from an approved agent. Passport also lets a signed-in browser call
 * `auth:api` routes with its session cookie; that path is refused, so `mcp:revoke` disconnects everything.
 */
class EnsureMcpOwner
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || ! self::isOwner($user) || ! $user->token() instanceof AccessToken || ! $user->tokenCan(Registrar::OAUTH_SCOPE)) {
            return response()->json(['message' => 'This account cannot use the Earmark MCP server.'], 403);
        }

        return $next($request);
    }

    public static function isOwner(User $user): bool
    {
        $owner = mb_strtolower(trim(Config::string('access.mcp_user_email', '')));

        return $owner !== ''
            && mb_strtolower(trim($user->email)) === $owner
            && in_array($owner, Config::array('access.auth_allowlist', []), true);
    }
}
