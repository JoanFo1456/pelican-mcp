<?php

namespace JoanFo\Mcp\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Lets browser based MCP clients reach discovery, the token endpoints and the
 * MCP endpoint. A wildcard origin is safe here: nothing on these routes uses
 * cookies, every credential travels in the request itself.
 */
class AllowCors
{
    public function handle(Request $request, Closure $next): SymfonyResponse
    {
        $response = $request->isMethod('OPTIONS') ? new Response('', Response::HTTP_NO_CONTENT) : $next($request);

        $response->headers->add([
            'Access-Control-Allow-Origin' => '*',
            'Access-Control-Allow-Methods' => 'GET, POST, DELETE, OPTIONS',
            'Access-Control-Allow-Headers' => 'Authorization, Content-Type, Accept, Mcp-Protocol-Version, Mcp-Session-Id, Mcp-Method, Last-Event-ID, X-MCP-Key',
            'Access-Control-Expose-Headers' => 'WWW-Authenticate, Mcp-Session-Id, MCP-Protocol-Version',
            'Access-Control-Max-Age' => '86400',
        ]);

        return $response;
    }
}
