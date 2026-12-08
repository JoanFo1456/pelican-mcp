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
 * @property string $code
 * @property int $oauth_client_id
 * @property int $server_id
 * @property int $user_id
 * @property int|null $key_id
 * @property string[] $scopes
 * @property string $redirect_uri
 * @property string $code_challenge
 * @property string|null $resource
 * @property Carbon|null $used_at
 * @property Carbon $expires_at
 * @property-read McpOAuthClient $client
 * @property-read Server|null $server
 * @property-read User|null $user
 *
 * @method static Builder<static>|McpOAuthCode query()
 */
class McpOAuthCode extends Model
{
    protected $table = 'mcp_oauth_codes';

    protected $fillable = [
        'code',
        'oauth_client_id',
        'server_id',
        'user_id',
        'key_id',
        'scopes',
        'redirect_uri',
        'code_challenge',
        'resource',
        'used_at',
        'expires_at',
    ];

    protected $hidden = ['code'];

    protected function casts(): array
    {
        return [
            'oauth_client_id' => 'int',
            'server_id' => 'int',
            'user_id' => 'int',
            'key_id' => 'int',
            'scopes' => 'array',
            'used_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(McpOAuthClient::class, 'oauth_client_id');
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return string[] */
    public function scopeList(): array
    {
        return array_values(array_filter((array) $this->scopes, 'is_string'));
    }
}
