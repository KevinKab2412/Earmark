<?php

use App\Http\Middleware\EnsureMcpOwner;
use App\Mcp\Servers\EarmarkServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;

// OAuth discovery and client registration, so an agent such as Hermes can ask the owner for access.
// Registration needs no sign-in, so it is rate limited.
Route::middleware('throttle:10,1,mcp-oauth')->group(fn () => Mcp::oauthRoutes());

Mcp::web('/mcp/earmark', EarmarkServer::class)
    ->middleware(['throttle:60,1,mcp', 'auth:api', EnsureMcpOwner::class]);
