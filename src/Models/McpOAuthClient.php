<?php

namespace JoanFo\Mcp\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A dynamically registered (RFC 7591) public client. Its name and redirect URIs
 * come from whoever registered it and are never trusted for display.
 *
 * @property int $id
 * @property string $client_id
 * @property string $name
 * @property string[] $redirect_uris
 * @property string|null $registered_ip
 * @property Carbon|null $last_used_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static Builder<static>|McpOAuthClient query()
 */
class McpOAuthClient extends Model
{
    protected $table = 'mcp_oauth_clients';

    protected $fillable = [
        'client_id',
        'name',
        'redirect_uris',
        'registered_ip',
        'last_used_at',
    ];

    protected function casts(): array
    {
        return [
            'redirect_uris' => 'array',
            'last_used_at' => 'datetime',
        ];
    }

    public function keys(): HasMany
    {
        return $this->hasMany(McpKey::class, 'oauth_client_id');
    }

    /** @return string[] */
    public function redirectUris(): array
    {
        return array_values(array_filter((array) $this->redirect_uris, 'is_string'));
    }
}
