<?php

use App\Http\Middleware\EnsureMcpBearerToken;
use App\Mcp\Servers\EarmarkServer;
use Laravel\Mcp\Facades\Mcp;

Mcp::web('/mcp/earmark', EarmarkServer::class)->middleware(['throttle:60,1', EnsureMcpBearerToken::class]);
