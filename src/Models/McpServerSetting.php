<?php

namespace Joanfo\Mcp\Models;

use App\Models\Server;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $server_id
 * @property bool $enabled
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Server $server
 */
class McpServerSetting extends Model
{
    protected $table = 'mcp_server_settings';

    protected $fillable = [
        'server_id',
        'enabled',
    ];

    protected function casts(): array
    {
        return [
            'server_id' => 'int',
            'enabled' => 'bool',
        ];
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public static function isEnabled(?Server $server): bool
    {
        if (!$server) {
            return false;
        }

        return (bool) static::query()->where('server_id', $server->id)->value('enabled');
    }

    public static function setEnabled(Server $server, bool $enabled): void
    {
        static::query()->updateOrCreate(
            ['server_id' => $server->id],
            ['enabled' => $enabled],
        );
    }
}
