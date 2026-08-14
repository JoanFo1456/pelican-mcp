<?php

namespace Joanfo\Mcp\Mcp;

use App\Enums\SubuserPermission;
use App\Models\Server;
use App\Models\User;
use Joanfo\Mcp\Models\McpKey;

/**
 * Everything a tool needs to know about the caller: which key was used, which
 * server it points at and who owns it.
 */
class McpContext
{
    public function __construct(
        public readonly McpKey $key,
        public readonly Server $server,
        public readonly User $user,
    ) {}

    /**
     * A permission is only effective when the key was granted the scope *and*
     * the user still holds the permission on the server. Revoking a subuser's
     * permission therefore instantly narrows every key they issued.
     */
    public function allows(SubuserPermission|string|null $permission): bool
    {
        if ($permission === null) {
            return true;
        }

        $value = $permission instanceof SubuserPermission ? $permission->value : $permission;

        return $this->key->hasScope($value) && $this->user->can($value, $this->server);
    }
}
