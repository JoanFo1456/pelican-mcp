<?php

namespace JoanFo\Mcp\Models;

use App\Models\Server;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $server_id
 * @property int $user_id
 * @property int|null $oauth_client_id
 * @property string $name
 * @property string $identifier
 * @property string $token
 * @property string|null $refresh_token
 * @property string|null $previous_refresh_token
 * @property string[] $scopes
 * @property string[]|null $allowed_ips
 * @property Carbon|null $last_used_at
 * @property Carbon|null $expires_at
 * @property Carbon|null $token_expires_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Server $server
 * @property-read User $user
 * @property-read McpOAuthClient|null $oauthClient
 *
 * @method static Builder<static>|McpKey query()
 */
class McpKey extends Model
{
    protected $table = 'mcp_keys';

    protected $fillable = [
        'server_id',
        'user_id',
        'oauth_client_id',
        'name',
        'identifier',
        'token',
        'refresh_token',
        'previous_refresh_token',
        'scopes',
        'allowed_ips',
        'expires_at',
        'token_expires_at',
    ];

    protected $hidden = ['token', 'refresh_token', 'previous_refresh_token'];

    protected function casts(): array
    {
        return [
            'server_id' => 'int',
            'user_id' => 'int',
            'oauth_client_id' => 'int',
            'scopes' => 'array',
            'allowed_ips' => 'array',
            'last_used_at' => 'datetime',
            'expires_at' => 'datetime',
            'token_expires_at' => 'datetime',
        ];
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function oauthClient(): BelongsTo
    {
        return $this->belongsTo(McpOAuthClient::class, 'oauth_client_id');
    }

    public function isOAuth(): bool
    {
        return $this->oauth_client_id !== null;
    }

    public function isExpired(): bool
    {
        if ($this->expires_at !== null && $this->expires_at->isPast()) {
            return true;
        }

        return $this->token_expires_at !== null && $this->token_expires_at->isPast();
    }

    public function allowsIp(?string $ip): bool
    {
        if (empty($this->allowed_ips)) {
            return true;
        }

        return $ip !== null && in_array($ip, $this->allowed_ips, true);
    }

    /** @return string[] */
    public function scopeList(): array
    {
        return array_values(array_filter((array) $this->scopes, 'is_string'));
    }

    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopeList(), true);
    }
}
