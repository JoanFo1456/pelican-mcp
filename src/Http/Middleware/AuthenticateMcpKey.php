<?php

namespace Joanfo\Mcp\Http\Middleware;

use App\Facades\LogTarget;
use App\Models\Server;
use App\Models\User;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Joanfo\Mcp\Mcp\McpContext;
use Joanfo\Mcp\Models\McpKey;
use Joanfo\Mcp\Models\McpServerSetting;
use Joanfo\Mcp\Services\McpKeyService;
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
        $token = $this->extractToken($request);

        if ($token === null) {
            return $this->deny('Missing MCP key. Send it as "Authorization: Bearer <key>".');
        }

        $key = $this->keyService->resolve($token);

        if (!$key) {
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

        $this->touch($key);

        app()->instance(McpContext::class, new McpContext($key, $server, $user)); // @phpstan-ignore myCustomRules.forbiddenGlobalFunctions

        return $next($request);
    }

    private function extractToken(Request $request): ?string
    {
        $bearer = $request->bearerToken();
        if (is_string($bearer) && $bearer !== '') {
            return $bearer;
        }

        $header = $request->header('X-MCP-Key');
        if (is_string($header) && $header !== '') {
            return $header;
        }

        if (config('mcp.allow_query_token')) {
            $query = $request->query('key');
            if (is_string($query) && $query !== '') {
                return $query;
            }
        }

        return null;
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

    private function touch(McpKey $key): void
    {
        $throttle = (int) config('mcp.last_used_throttle', 60);

        if ($key->last_used_at && $key->last_used_at->diffInSeconds(now(), true) < $throttle) {
            return;
        }

        $key->forceFill(['last_used_at' => now()])->saveQuietly();
    }

    private function deny(string $message): JsonResponse
    {
        return new JsonResponse([
            'jsonrpc' => '2.0',
            'id' => null,
            'error' => ['code' => -32001, 'message' => $message],
        ], Response::HTTP_UNAUTHORIZED, [
            'WWW-Authenticate' => 'Bearer realm="mcp"',
        ]);
    }
}
