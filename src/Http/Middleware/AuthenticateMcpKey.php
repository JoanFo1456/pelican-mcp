<?php

namespace JoanFo\Mcp\Http\Middleware;

use App\Facades\LogTarget;
use App\Models\Server;
use App\Models\User;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use JoanFo\Mcp\Mcp\McpContext;
use JoanFo\Mcp\Models\McpKey;
use JoanFo\Mcp\Models\McpServerSetting;
use JoanFo\Mcp\Services\McpKeyService;
use JoanFo\Mcp\Services\OAuthService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves the MCP key on the request into a server, a user and a context. The
 * key alone decides which server the call lands on, which is what lets a single
 * shared endpoint URL serve every server on the panel.
 */
class AuthenticateMcpKey
{
    public function __construct(private readonly McpKeyService $keyService) {}

    public function handle(Request $request, Closure $next): Response
    {
        [$token, $fromHeader] = $this->extractToken($request);

        if ($token === null) {
            return $this->deny('Missing MCP key. Send it as "Authorization: Bearer <key>".', false);
        }

        $key = $this->keyService->resolve($token);

        // OAuth access tokens are only accepted in the Authorization header.
        if (!$key || ($key->isOAuth() && !$fromHeader)) {
            return $this->deny('That MCP key is not valid.');
        }

        if ($key->isExpired()) {
            return $this->deny('That MCP key has expired.');
        }

        if (!$key->allowsIp($request->ip())) {
            return $this->deny('That MCP key is not allowed from this IP address.');
        }

        /** @var Server|null $server */
        $server = $key->server;

        /** @var User|null $user */
        $user = $key->user;

        if (!$server || !$user) {
            return $this->deny('The server or user this key belongs to no longer exists.');
        }

        if (!McpServerSetting::isEnabled($server)) {
            return $this->deny('MCP is disabled for this server.');
        }

        if ($server->isSuspended()) {
            return $this->deny('This server is suspended.');
        }

        if (!$this->userCanAccess($user, $server)) {
            return $this->deny('The user this key belongs to no longer has access to this server.');
        }

        // Authenticate for the rest of the request so policies, the user() helper
        // and the activity log all resolve to the key's owner.
        Auth::setUser($user);
        LogTarget::setActor($user);
        LogTarget::setSubject($server);

        $this->markUsed($key);

        app()->instance(McpContext::class, new McpContext($key, $server, $user)); // @phpstan-ignore myCustomRules.forbiddenGlobalFunctions

        return $next($request);
    }

    /** @return array{0: ?string, 1: bool} the token and whether it came from the Authorization header */
    private function extractToken(Request $request): array
    {
        $bearer = $request->bearerToken();
        if (is_string($bearer) && $bearer !== '') {
            return [$bearer, true];
        }

        $header = $request->header('X-MCP-Key');
        if (is_string($header) && $header !== '') {
            return [$header, false];
        }

        if (config('mcp.allow_query_token')) {
            $query = $request->query('key');
            if (is_string($query) && $query !== '') {
                return [$query, false];
            }
        }

        return [null, false];
    }

    private function userCanAccess(User $user, Server $server): bool
    {
        if ($server->owner_id === $user->id) {
            return true;
        }

        if ($server->subusers()->where('user_id', $user->id)->exists()) {
            return true;
        }

        return $user->can('view', $server);
    }

    private function markUsed(McpKey $key): void
    {
        $throttle = (int) config('mcp.last_used_throttle', 60);

        if ($key->last_used_at && $key->last_used_at->diffInSeconds(now(), true) < $throttle) {
            return;
        }

        $key->forceFill(['last_used_at' => now()])->saveQuietly();
    }

    private function deny(string $message, bool $invalidToken = true): JsonResponse
    {
        // RFC 9728: point OAuth capable clients at the protected resource metadata.
        $challenge = 'Bearer realm="mcp"';

        if (config('mcp.oauth.enabled')) {
            $challenge .= ', resource_metadata="' . OAuthService::resourceMetadataUrl() . '"';
        }

        if ($invalidToken) {
            $challenge .= ', error="invalid_token", error_description="' . str_replace(['"', '\\'], '', $message) . '"';
        }

        return new JsonResponse([
            'jsonrpc' => '2.0',
            'id' => null,
            'error' => ['code' => -32001, 'message' => $message],
        ], Response::HTTP_UNAUTHORIZED, [
            'WWW-Authenticate' => $challenge,
        ]);
    }
}
