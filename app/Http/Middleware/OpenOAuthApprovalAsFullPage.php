<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * The OAuth approval page is plain HTML. Inertia shows plain HTML from a background visit (such as
 * the redirect after logging in) in a sandboxed pop-up where its Authorize form cannot submit, so
 * those visits load the page in full instead.
 */
class OpenOAuthApprovalAsFullPage
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->header('X-Inertia') && $request->routeIs('passport.authorizations.authorize')) {
            return Inertia::location($request->fullUrl());
        }

        return $next($request);
    }
}
