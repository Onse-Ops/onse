<?php

use App\Http\Middleware\EnsureApiUserIsActive;
use App\Mcp\Servers\OnseServer;
use Laravel\Mcp\Facades\Mcp;

// MCP server (PRD §11): personal access tokens from Settings → API tokens.
Mcp::web('/mcp', OnseServer::class)->middleware(['audit:mcp', 'auth:sanctum', EnsureApiUserIsActive::class, 'throttle:120,1']);
