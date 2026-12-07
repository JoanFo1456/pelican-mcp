<?php

namespace JoanFo\Mcp\Services;

use App\Models\Server;
use App\Models\User;
use Illuminate\Support\Str;
use JoanFo\Mcp\Models\McpKey;
use JoanFo\Mcp\Models\McpOAuthClient;

class McpKeyService
{
    public const RefreshPrefix = 'pmcr_';

    /**
     * Creates a key and returns the model plus the plaintext token. The token is
     * only ever available here, the database keeps a SHA-256 hash of it.
     *
     * @param  string[]  $scopes
     * @param  string[]|null  $allowedIps
     * @return array{key: McpKey, token: string}
     */
    public function create(Server $server, User $user, string $name, array $scopes, ?string $expiresAt = null, ?array $allowedIps = null): array
    {
        $identifier = $this->uniqueIdentifier();
        $secret = Str::random((int) config('mcp.secret_length', 40));
        $token = config('mcp.token_prefix', 'pmcp_') . $identifier . $secret;

        $key = McpKey::query()->create([
            'server_id' => $server->id,
            'user_id' => $user->id,
            'name' => $name,
            'identifier' => $identifier,
            'token' => static::hash($token),
            'scopes' => array_values(array_unique($scopes)),
            'allowed_ips' => $allowedIps ?: null,
            'expires_at' => $expiresAt,
        ]);

        return ['key' => $key, 'token' => $token];
    }

    /**
     * Creates the key behind an OAuth grant. It works like any other key, but its
     * access token is short-lived and replaced through the refresh token.
     *
     * @param  string[]  $scopes
     * @return array{key: McpKey, token: string, refresh_token: string}
     */
    public function createGrant(Server $server, User $user, McpOAuthClient $client, array $scopes): array
    {
        $identifier = $this->uniqueIdentifier();
        $tokens = $this->newTokens($identifier);

        $key = McpKey::query()->create([
            'server_id' => $server->id,
            'user_id' => $user->id,
            'oauth_client_id' => $client->id,
            'name' => $client->name,
            'identifier' => $identifier,
            'token' => static::hash($tokens['token']),
            'refresh_token' => static::hash($tokens['refresh_token']),
            'scopes' => array_values(array_unique($scopes)),
            'expires_at' => now()->addSeconds((int) config('mcp.oauth.refresh_ttl')),
            'token_expires_at' => now()->addSeconds((int) config('mcp.oauth.access_ttl')),
        ]);

        return ['key' => $key, ...$tokens];
    }

    /** @return array{token: string, refresh_token: string} */
    public function newTokensFor(McpKey $key): array
    {
        return $this->newTokens($key->identifier);
    }

    /**
     * Swaps both tokens of a grant, but only if the presented refresh token is
     * still the current one. Returns false when another request rotated first.
     * Refreshing never extends a grant past grant_ttl after it was allowed.
     *
     * @param  array{token: string, refresh_token: string}  $tokens
     */
    public function rotate(McpKey $key, string $refreshHash, array $tokens): bool
    {
        $expiresAt = now()->addSeconds((int) config('mcp.oauth.refresh_ttl'));
        $limit = ($key->created_at ?? now())->copy()->addSeconds((int) config('mcp.oauth.grant_ttl', 90 * 86400));

        $updated = McpKey::query()
            ->whereKey($key->id)
            ->where('refresh_token', $refreshHash)
            ->update([
                'token' => static::hash($tokens['token']),
                'refresh_token' => static::hash($tokens['refresh_token']),
                'previous_refresh_token' => $refreshHash,
                'expires_at' => $expiresAt->min($limit),
                'token_expires_at' => now()->addSeconds((int) config('mcp.oauth.access_ttl'))->min($limit),
                'updated_at' => now(),
            ]);

        return $updated === 1;
    }

    /**
     * Ends the OAuth grants a user holds, on one server or on all of them. Used
     * when their access, their mcp.create permission or their password changes.
     */
    public static function revokeGrants(int $userId, ?int $serverId = null): void
    {
        McpKey::query()
            ->whereNotNull('oauth_client_id')
            ->where('user_id', $userId)
            ->when($serverId !== null, fn ($query) => $query->where('server_id', $serverId))
            ->delete();
    }

    /**
     * Finds the OAuth grant a refresh token was issued for, without checking the
     * secret part. Callers compare the hash themselves.
     */
    public function grantForRefreshToken(string $token): ?McpKey
    {
        $identifier = $this->identifierOf($token, static::RefreshPrefix);

        if ($identifier === null) {
            return null;
        }

        /** @var McpKey|null $key */
        $key = McpKey::query()->where('identifier', $identifier)->whereNotNull('oauth_client_id')->first();

        return $key;
    }

    /**
     * Resolves a plaintext token to its key. Returns null when the token is
     * malformed, unknown or does not match the stored hash.
     */
    public function resolve(string $token): ?McpKey
    {
        $identifier = $this->identifierOf($token, (string) config('mcp.token_prefix', 'pmcp_'));
        if ($identifier === null) {
            return null;
        }

        /** @var McpKey|null $key */
        $key = McpKey::query()->where('identifier', $identifier)->first();
        if (!$key) {
            return null;
        }

        return hash_equals($key->token, static::hash($token)) ? $key : null;
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function endpoint(): string
    {
        return rtrim((string) config('app.url'), '/') . '/' . trim((string) config('mcp.path', 'api/mcp'), '/');
    }

    private function identifierOf(string $token, string $prefix): ?string
    {
        $length = (int) config('mcp.identifier_length', 16);

        if (!str_starts_with($token, $prefix)) {
            return null;
        }

        $identifier = substr($token, strlen($prefix), $length);

        return strlen($identifier) === $length ? $identifier : null;
    }

    /** @return array{token: string, refresh_token: string} */
    private function newTokens(string $identifier): array
    {
        $length = (int) config('mcp.secret_length', 40);

        return [
            'token' => config('mcp.token_prefix', 'pmcp_') . $identifier . Str::random($length),
            'refresh_token' => static::RefreshPrefix . $identifier . Str::random($length),
        ];
    }

    private function uniqueIdentifier(): string
    {
        $length = (int) config('mcp.identifier_length', 16);

        do {
            $identifier = Str::random($length);
        } while (McpKey::query()->where('identifier', $identifier)->exists());

        return $identifier;
    }
}
