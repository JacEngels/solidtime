<?php

declare(strict_types=1);

use App\Mcp\Servers\SolidtimeServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;

// OAuth discovery (RFC 8414 / RFC 9728) and dynamic client registration (RFC 7591) for MCP clients like Claude.
// The authorization and token endpoints are the ones of Passport. The registration is public, so it is rate limited.
Route::middleware('throttle:30,1')->group(static function (): void {
    Mcp::oauthRoutes();
});

// MCP server, authenticated with an OAuth access token or a personal API token of the user
Mcp::web('/mcp', SolidtimeServer::class)
    ->middleware(['throttle:api', 'auth:api', 'verified']);
