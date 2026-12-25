<?php

namespace JoanFo\Mcp\Services;

use App\Models\Server;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use JoanFo\Mcp\Mcp\ToolRegistry;
use JoanFo\Mcp\Models\McpKey;
use JoanFo\Mcp\Models\McpOAuthClient;
use JoanFo\Mcp\Models\McpOAuthCode;
use JoanFo\Mcp\Models\McpServerSetting;

/**
 * The authorization server: dynamic client registration, authorization codes
 * with PKCE, refresh token rotation and revocation. Every grant ends up as an
 * McpKey, so the MCP endpoint checks it like any other key.
 */
class OAuthService
{
    public function __construct(
        private readonly McpKeyService $keys,
        private readonly ToolRegistry $registry,
    ) {}

    public static function issuer(): string
    {
        return rtrim((string) config('app.url'), '/');
    }

    public static function url(string $endpoint): string
    {
        return static::issuer() . '/' . trim((string) config('mcp.oauth.path', 'mcp/oauth'), '/') . '/' . $endpoint;
    }

    public static function resourceMetadataUrl(): string
    {
        return static::issuer() . '/.well-known/oauth-protected-resource/' . trim((string) config('mcp.path', 'api/mcp'), '/');
    }

    /** @return array<string, mixed> */
    public function protectedResourceMetadata(): array
    {
        return [
            'resource' => McpKeyService::endpoint(),
            'authorization_servers' => [static::issuer()],
            'bearer_methods_supported' => ['header'],
            'resource_name' => (string) config('app.name', 'Pelican'),
        ];
    }

    /** @return array<string, mixed> */
    public function authorizationServerMetadata(): array
    {
        return [
            'issuer' => static::issuer(),
            'authorization_endpoint' => static::url('authorize'),
            'token_endpoint' => static::url('token'),
            'registration_endpoint' => static::url('register'),
            'revocation_endpoint' => static::url('revoke'),
            'scopes_supported' => $this->registry->scopes(),
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'revocation_endpoint_auth_methods_supported' => ['none'],
            'code_challenge_methods_supported' => ['S256'],
            'authorization_response_iss_parameter_supported' => true,
        ];
    }

    /**
     * RFC 7591 registration. Every client is public: there is no secret, PKCE
     * and the exact redirect URI are what bind a code to the app.
     *
     * @param  array<mixed>  $metadata
     *
     * @throws OAuthException
     */
    public function register(array $metadata, ?string $ip = null): McpOAuthClient
    {
        $uris = $metadata['redirect_uris'] ?? null;

        if (!is_array($uris) || $uris === [] || count($uris) > (int) config('mcp.oauth.max_redirect_uris', 10)) {
            throw new OAuthException('invalid_redirect_uri', 'Provide between one and ' . config('mcp.oauth.max_redirect_uris', 10) . ' redirect URIs.');
        }

        foreach ($uris as $uri) {
            if (!is_string($uri) || !$this->isAllowedRedirectUri($uri)) {
                throw new OAuthException('invalid_redirect_uri', 'Redirect URIs must use https, loopback http or an app scheme, without a fragment.');
            }
        }

        $grantTypes = $metadata['grant_types'] ?? ['authorization_code'];
        if (!is_array($grantTypes) || !in_array('authorization_code', $grantTypes, true)) {
            throw new OAuthException('invalid_client_metadata', 'Only the authorization_code grant is supported.');
        }

        $this->prune();

        // Caps never refuse a newcomer while unused registrations exist: the
        // oldest of them makes room, so one address cannot lock everyone out.
        $unused = fn () => McpOAuthClient::query()->whereNull('last_used_at')->whereDoesntHave('keys')->oldest('id');

        $this->evict($unused()->where('registered_ip', $ip), (int) config('mcp.oauth.max_unused_clients_per_ip', 20));
        $this->evict($unused(), (int) config('mcp.oauth.max_clients', 1000), McpOAuthClient::query()->count());

        if (McpOAuthClient::query()->count() >= (int) config('mcp.oauth.max_clients', 1000)) {
            throw new OAuthException('temporarily_unavailable', 'Too many registered clients, try again later.', 503);
        }

        return McpOAuthClient::query()->create([
            'client_id' => Str::random(40),
            'name' => $this->cleanName($metadata['client_name'] ?? null),
            'redirect_uris' => array_values(array_unique($uris)),
            'registered_ip' => $ip,
        ]);
    }

    /**
     * Deletes the oldest clients of the query until a new one fits under $cap.
     *
     * @param  Builder<McpOAuthClient>  $query
     */
    private function evict(Builder $query, int $cap, ?int $count = null): void
    {
        $excess = ($count ?? (clone $query)->count()) - $cap + 1;

        if ($excess > 0) {
            McpOAuthClient::query()->whereKey((clone $query)->limit($excess)->pluck('id'))->delete();
        }
    }

    /** @return array<string, mixed> */
    public function registrationResponse(McpOAuthClient $client): array
    {
        return [
            'client_id' => $client->client_id,
            'client_id_issued_at' => $client->created_at?->getTimestamp(),
            'client_name' => $client->name,
            'redirect_uris' => $client->redirectUris(),
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
        ];
    }

    public function isAllowedRedirectUri(string $uri): bool
    {
        if (strlen($uri) > 2000 || preg_match('/[\x00-\x20\x7f#\\\\]/', $uri)) {
            return false;
        }

        $parts = parse_url($uri);
        if ($parts === false || isset($parts['user']) || isset($parts['pass']) || !isset($parts['scheme'])) {
            return false;
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host'] ?? '');

        return match (true) {
            $scheme === 'https' => $host !== '',
            $scheme === 'http' => in_array($host, ['localhost', '127.0.0.1', '[::1]'], true),
            default => in_array($scheme, (array) config('mcp.oauth.custom_schemes', []), true)
                || preg_match('/^[a-z][a-z0-9-]*(\.[a-z0-9-]+)+$/', $scheme) === 1,
        };
    }

    /**
     * Exact match, except that loopback redirects may use any port (RFC 8252
     * section 7.3): native apps such as Claude Code pick a free one per sign-in.
     */
    public function matchesRedirectUri(McpOAuthClient $client, string $uri): bool
    {
        foreach ($client->redirectUris() as $registered) {
            if ($registered === $uri) {
                return true;
            }

            $loopback = $this->withoutLoopbackPort($registered);
            if ($loopback !== null && $loopback === $this->withoutLoopbackPort($uri)) {
                return true;
            }
        }

        return false;
    }

    public function isLoopback(string $uri): bool
    {
        return $this->withoutLoopbackPort($uri) !== null;
    }

    /**
     * Validates an authorization request. Problems with the client or redirect
     * URI are thrown as OAuthException and must never redirect; everything after
     * that is reported to the app through the redirect.
     *
     * @param  array<mixed>  $query
     * @return array{client_id: int, redirect_uri: string, state: ?string, error: ?string, error_description: ?string, code_challenge: string, resource: ?string, scopes: string[]}
     *
     * @throws OAuthException
     */
    public function validateAuthorizationRequest(array $query): array
    {
        $client = $this->findClient($query['client_id'] ?? null);

        $redirectUri = $query['redirect_uri'] ?? null;
        if ($redirectUri === null && count($client->redirectUris()) === 1 && !$this->isLoopback($client->redirectUris()[0])) {
            $redirectUri = $client->redirectUris()[0];
        }

        if (!is_string($redirectUri) || !$this->matchesRedirectUri($client, $redirectUri)) {
            throw new OAuthException('invalid_request', 'The redirect URI is not registered for this app.');
        }

        $state = $query['state'] ?? null;
        $state = is_string($state) && $state !== '' ? substr($state, 0, 1024) : null;

        $request = [
            'client_id' => $client->id,
            'redirect_uri' => $redirectUri,
            'state' => $state,
            'error' => null,
            'error_description' => null,
            'code_challenge' => '',
            'resource' => null,
            'scopes' => [],
        ];

        $challenge = $query['code_challenge'] ?? null;
        $resource = $query['resource'] ?? null;

        [$error, $description] = match (true) {
            ($query['response_type'] ?? null) !== 'code' => ['unsupported_response_type', 'Only response_type=code is supported.'],
            ($query['code_challenge_method'] ?? null) !== 'S256' => ['invalid_request', 'PKCE with code_challenge_method=S256 is required.'],
            !is_string($challenge) || preg_match('/^[A-Za-z0-9_-]{43}$/', $challenge) !== 1 => ['invalid_request', 'The code_challenge is malformed.'],
            $resource !== null && (!is_string($resource) || !$this->isOurResource($resource)) => ['invalid_target', 'The resource is not this MCP server.'],
            default => [null, null],
        };

        if ($error !== null) {
            return [...$request, 'error' => $error, 'error_description' => $description];
        }

        $requested = is_string($query['scope'] ?? null) ? preg_split('/\s+/', trim($query['scope'])) : [];

        return [
            ...$request,
            'code_challenge' => (string) $challenge,
            'resource' => is_string($resource) ? $resource : null,
            // Preselected on the consent page, so destructive ones stay unticked.
            'scopes' => array_values(array_diff(array_intersect($this->registry->scopes(), $requested ?: []), $this->registry->destructiveScopes())),
        ];
    }

    /** @param  array<string, string|null>  $params */
    public function redirectUrl(string $redirectUri, array $params): string
    {
        $params['iss'] = static::issuer();
        $query = http_build_query(array_filter($params, fn ($value) => $value !== null), '', '&', PHP_QUERY_RFC3986);

        return $redirectUri . (str_contains($redirectUri, '?') ? '&' : '?') . $query;
    }

    /**
     * Servers this user may connect an app to: MCP enabled, not suspended, and
     * allowed to create MCP keys there.
     *
     * @return Collection<int, Server>
     */
    public function eligibleServers(User $user): Collection
    {
        $enabled = McpServerSetting::query()->where('enabled', true)->pluck('server_id');

        /** @var Collection<int, Server> $servers */
        $servers = $user->accessibleServers()
            ->whereIn('servers.id', $enabled)
            ->distinct()
            ->orderBy('servers.name')
            ->limit(200)
            ->get();

        return $servers->filter(fn (Server $server) => $this->canConnect($user, $server))->values();
    }

    public function canConnect(User $user, Server $server): bool
    {
        return McpServerSetting::isEnabled($server)
            && !$server->isSuspended()
            && $user->can('mcp.create', $server)
            && ($server->owner_id === $user->id || $server->subusers()->where('user_id', $user->id)->exists() || $user->can('view', $server));
    }

    /** @return string[] */
    public function grantableScopes(User $user, Server $server): array
    {
        return array_values(array_filter($this->registry->scopes(), fn (string $scope) => $user->can($scope, $server)));
    }

    /**
     * @param  array{client_id: int, redirect_uri: string, code_challenge: string, resource: ?string}  $request
     * @param  string[]  $scopes
     */
    public function issueCode(array $request, User $user, Server $server, array $scopes): string
    {
        $code = Str::random(64);

        McpOAuthCode::query()->create([
            'code' => McpKeyService::hash($code),
            'oauth_client_id' => $request['client_id'],
            'server_id' => $server->id,
            'user_id' => $user->id,
            'scopes' => array_values($scopes),
            'redirect_uri' => $request['redirect_uri'],
            'code_challenge' => $request['code_challenge'],
            'resource' => $request['resource'],
            'expires_at' => now()->addSeconds((int) config('mcp.oauth.code_ttl', 120)),
        ]);

        McpOAuthClient::query()->whereKey($request['client_id'])->update(['last_used_at' => now()]);

        return $code;
    }

    /**
     * @param  array<mixed>  $input
     * @return array<string, mixed>
     *
     * @throws OAuthException
     */
    public function token(array $input): array
    {
        return match ($input['grant_type'] ?? null) {
            'authorization_code' => $this->exchangeCode($input),
            'refresh_token' => $this->refresh($input),
            default => throw new OAuthException('unsupported_grant_type', 'Use authorization_code or refresh_token.'),
        };
    }

    /**
     * @param  array<mixed>  $input
     * @return array<string, mixed>
     *
     * @throws OAuthException
     */
    private function exchangeCode(array $input): array
    {
        $client = $this->findClient($input['client_id'] ?? null, true);
        $code = $input['code'] ?? null;

        if (!is_string($code) || $code === '') {
            throw new OAuthException('invalid_request', 'The code is missing.');
        }

        /** @var McpOAuthCode|null $record */
        $record = McpOAuthCode::query()->where('code', McpKeyService::hash($code))->first();

        if (!$record || $record->oauth_client_id !== $client->id) {
            throw new OAuthException('invalid_grant', 'The code is invalid.');
        }

        // Claim first so a code is spent by its first use, successful or not.
        $claimed = McpOAuthCode::query()->whereKey($record->id)->whereNull('used_at')->update(['used_at' => now()]);

        if ($claimed !== 1) {
            // A replayed code means it leaked: revoke what it was exchanged for.
            if ($record->key_id) {
                McpKey::query()->whereKey($record->key_id)->delete();
            }

            throw new OAuthException('invalid_grant', 'The code was already used.');
        }

        $redirectUri = $input['redirect_uri'] ?? null;
        $verifier = $input['code_verifier'] ?? null;
        $resource = $input['resource'] ?? null;

        $problem = match (true) {
            $record->expires_at->isPast() => 'The code has expired.',
            $redirectUri !== $record->redirect_uri && !($redirectUri === null && $client->redirectUris() === [$record->redirect_uri]) => 'The redirect_uri does not match the authorization request.',
            !is_string($verifier) || preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verifier) !== 1 => 'The code_verifier is missing or malformed.',
            !hash_equals($record->code_challenge, rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=')) => 'The code_verifier does not match the code_challenge.',
            default => null,
        };

        if ($problem !== null) {
            throw new OAuthException('invalid_grant', $problem);
        }

        if ($resource !== null && (!is_string($resource) || !$this->isOurResource($resource))) {
            throw new OAuthException('invalid_target', 'The resource is not this MCP server.');
        }

        $user = $record->user;
        $server = $record->server;

        if (!$user || !$server || !$this->canConnect($user, $server)) {
            throw new OAuthException('invalid_grant', 'The account no longer has MCP access to that server.');
        }

        // Never more than the user holds right now.
        $scopes = array_values(array_intersect($record->scopeList(), $this->grantableScopes($user, $server)));
        if ($scopes === []) {
            throw new OAuthException('invalid_scope', 'None of the granted permissions are still held.');
        }

        $grant = $this->keys->createGrant($server, $user, $client, $scopes);
        $record->forceFill(['key_id' => $grant['key']->id])->saveQuietly();

        $this->prune();

        return $this->tokenResponse($grant['token'], $grant['refresh_token'], $scopes);
    }

    /**
     * @param  array<mixed>  $input
     * @return array<string, mixed>
     *
     * @throws OAuthException
     */
    private function refresh(array $input): array
    {
        $client = $this->findClient($input['client_id'] ?? null, true);
        $token = $input['refresh_token'] ?? null;

        $key = is_string($token) ? $this->keys->grantForRefreshToken($token) : null;

        if (!is_string($token) || !$key) {
            throw new OAuthException('invalid_grant', 'The refresh token is invalid.');
        }

        $hash = McpKeyService::hash($token);

        if ($key->oauth_client_id !== $client->id) {
            throw new OAuthException('invalid_grant', 'The refresh token is invalid.');
        }

        $isPrevious = $key->previous_refresh_token !== null && hash_equals($key->previous_refresh_token, $hash);

        if (!$isPrevious && ($key->refresh_token === null || !hash_equals($key->refresh_token, $hash))) {
            throw new OAuthException('invalid_grant', 'The refresh token is invalid.');
        }

        $user = $key->user;
        $server = $key->server;

        if ($key->expires_at?->isPast() || !$user || !$server || !$this->canConnect($user, $server)) {
            $key->delete();

            throw new OAuthException('invalid_grant', 'The grant has expired or the account lost MCP access to the server.');
        }

        // A parallel request that rotated this token moments ago left its result
        // behind: hand out the same tokens instead of treating it as theft.
        $cacheKey = 'mcp-oauth-rotation:' . $hash;
        $grace = (int) config('mcp.oauth.refresh_grace', 30);
        $tokens = $grace > 0 ? $this->rotationResult($cacheKey) : null;

        if ($tokens === null) {
            // A rotated-out token coming back after the grace window means two
            // parties hold it.
            if ($isPrevious) {
                $key->delete();

                throw new OAuthException('invalid_grant', 'The refresh token was already used, the grant has been revoked.');
            }

            $tokens = $this->keys->newTokensFor($key);

            // The cache entry doubles as a lock: only the first request rotates.
            if ($grace > 0 && !Cache::add($cacheKey, Crypt::encryptString((string) json_encode($tokens)), $grace)) {
                $tokens = $this->rotationResult($cacheKey) ?? throw new OAuthException('invalid_grant', 'The refresh token is being rotated, try again.');
            } elseif (!$this->keys->rotate($key, $hash, $tokens)) {
                Cache::forget($cacheKey);
                $key->delete();

                throw new OAuthException('invalid_grant', 'The refresh token was already used, the grant has been revoked.');
            } else {
                $client->forceFill(['last_used_at' => now()])->saveQuietly();
            }
        }

        return $this->tokenResponse($tokens['token'], $tokens['refresh_token'], $key->scopeList());
    }

    /** @return array{token: string, refresh_token: string}|null */
    private function rotationResult(string $cacheKey): ?array
    {
        $cached = Cache::get($cacheKey);

        if (!is_string($cached)) {
            return null;
        }

        /** @var array{token: string, refresh_token: string} $tokens */
        $tokens = json_decode(Crypt::decryptString($cached), true);

        return $tokens;
    }

    /**
     * RFC 7009. Unknown tokens are not an error, and only OAuth grants can be
     * revoked here: static keys are managed on the MCP page.
     *
     * @param  array<mixed>  $input
     */
    public function revoke(array $input): void
    {
        $token = $input['token'] ?? null;

        if (!is_string($token) || $token === '') {
            return;
        }

        $hash = McpKeyService::hash($token);
        $key = $this->keys->grantForRefreshToken($token);

        if ($key && ($key->refresh_token === null || !hash_equals($key->refresh_token, $hash))) {
            $key = null;
        }

        $key ??= $this->keys->resolve($token);

        if (!$key || !$key->isOAuth()) {
            return;
        }

        $clientId = $input['client_id'] ?? null;
        if (is_string($clientId) && $key->oauthClient?->client_id !== $clientId) {
            return;
        }

        $key->delete();
    }

    /**
     * Removes expired codes and grants, and registrations nobody uses. Runs on
     * registration and code exchange, so it needs no scheduler.
     */
    public function prune(): void
    {
        McpOAuthCode::query()->where('expires_at', '<', now()->subHour())->delete();

        McpKey::query()->whereNotNull('oauth_client_id')->where('expires_at', '<', now())->delete();

        McpOAuthClient::query()
            ->whereDoesntHave('keys')
            ->where(function (Builder $query) {
                $query->where(fn (Builder $query) => $query
                    ->whereNull('last_used_at')
                    ->where('created_at', '<', now()->subSeconds((int) config('mcp.oauth.unused_client_ttl'))))
                    ->orWhere('last_used_at', '<', now()->subSeconds((int) config('mcp.oauth.inactive_client_ttl')));
            })
            ->delete();
    }

    /**
     * @param  string[]  $scopes
     * @return array<string, mixed>
     */
    private function tokenResponse(string $accessToken, string $refreshToken, array $scopes): array
    {
        return [
            'access_token' => $accessToken,
            'token_type' => 'Bearer',
            'expires_in' => (int) config('mcp.oauth.access_ttl', 3600),
            'refresh_token' => $refreshToken,
            'scope' => implode(' ', $scopes),
        ];
    }

    /** @throws OAuthException */
    private function findClient(mixed $clientId, bool $forToken = false): McpOAuthClient
    {
        $client = is_string($clientId) && $clientId !== ''
            ? McpOAuthClient::query()->where('client_id', $clientId)->first()
            : null;

        if (!$client) {
            throw $forToken
                ? new OAuthException('invalid_client', 'Unknown client.', 401)
                : new OAuthException('invalid_request', 'Unknown client. Register the app again.');
        }

        return $client;
    }

    /**
     * The token only ever works at this MCP endpoint, so the panel URL itself is
     * accepted as an alias for clients that send the origin.
     */
    private function isOurResource(string $resource): bool
    {
        $normalized = $this->normalizeUri($resource);

        return $normalized !== null
            && in_array($normalized, [$this->normalizeUri(McpKeyService::endpoint()), $this->normalizeUri(static::issuer())], true);
    }

    private function normalizeUri(string $uri): ?string
    {
        $parts = parse_url($uri);

        if ($parts === false || !isset($parts['scheme'], $parts['host']) || isset($parts['fragment']) || isset($parts['user'])) {
            return null;
        }

        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        $query = isset($parts['query']) ? '?' . $parts['query'] : '';

        return strtolower($parts['scheme']) . '://' . strtolower($parts['host']) . $port . rtrim($parts['path'] ?? '', '/') . $query;
    }

    private function withoutLoopbackPort(string $uri): ?string
    {
        if (preg_match('#^http://(localhost|127\.0\.0\.1|\[::1\])(?::\d{1,5})?([/?][^\#]*)?$#', $uri, $matches) !== 1) {
            return null;
        }

        return 'http://' . $matches[1] . ($matches[2] ?? '');
    }

    private function cleanName(mixed $name): string
    {
        $name = is_string($name) ? trim((string) preg_replace('/[\p{C}]+/u', '', $name)) : '';

        return $name === '' ? 'Unnamed app' : mb_substr($name, 0, 100);
    }
}
