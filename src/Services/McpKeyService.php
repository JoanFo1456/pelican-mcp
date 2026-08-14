<?php

namespace Joanfo\Mcp\Services;

use App\Models\Server;
use App\Models\User;
use Illuminate\Support\Str;
use Joanfo\Mcp\Models\McpKey;

class McpKeyService
{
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
     * Resolves a plaintext token to its key. Returns null when the token is
     * malformed, unknown or does not match the stored hash.
     */
    public function resolve(string $token): ?McpKey
    {
        $prefix = (string) config('mcp.token_prefix', 'pmcp_');
        $length = (int) config('mcp.identifier_length', 16);

        if (!str_starts_with($token, $prefix)) {
            return null;
        }

        $identifier = substr($token, strlen($prefix), $length);
        if (strlen($identifier) !== $length) {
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

    private function uniqueIdentifier(): string
    {
        $length = (int) config('mcp.identifier_length', 16);

        do {
            $identifier = Str::random($length);
        } while (McpKey::query()->where('identifier', $identifier)->exists());

        return $identifier;
    }
}
