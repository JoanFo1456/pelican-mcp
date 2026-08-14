<?php

return [
    'title' => 'MCP',
    'keys' => 'MCP Keys',
    'key' => 'MCP Key',

    'admin' => [
        'tab' => 'MCP',
        'section' => 'Model Context Protocol',
        'description' => 'When enabled, users of this server get an "MCP" page where they can issue scoped API keys. AI assistants (ChatGPT, Gemini, Claude, ...) use those keys to act on this server.',
        'enabled' => 'MCP enabled',
        'enabled_hint' => 'Saved immediately when toggled.',
        'enabled_notification' => 'MCP enabled for this server.',
        'disabled_notification' => 'MCP disabled. Existing keys for this server stop working.',
        'open_page' => 'Open MCP page',
        'active_keys' => 'Active keys',
    ],

    'connection' => [
        'title' => 'Connection details',
        'endpoint' => 'Endpoint URL',
        'transport' => 'Transport',
        'transport_value' => 'Streamable HTTP (POST, JSON-RPC 2.0)',
        'auth' => 'Authentication',
        'auth_value' => 'Authorization: Bearer <your key>',
        'server_name' => 'Server',
        'help' => 'Add this endpoint to your MCP client and give it one of the keys below. The key decides which server the calls hit and what the assistant is allowed to do there.',
    ],

    'table' => [
        'name' => 'Name',
        'identifier' => 'Identifier',
        'scopes' => 'Scopes',
        'scope_count' => ':count scopes',
        'last_used' => 'Last used',
        'never_used' => 'Never',
        'expires' => 'Expires',
        'no_expiry' => 'Never',
        'created' => 'Created',
        'created_by' => 'Created by',
        'empty' => 'No MCP keys yet',
        'empty_description' => 'Create a key to let an AI assistant manage this server.',
    ],

    'form' => [
        'name' => 'Name',
        'name_hint' => 'Something you recognise later, e.g. "Claude Desktop".',
        'expires_at' => 'Expires at',
        'expires_at_hint' => 'Leave empty for a key that never expires.',
        'allowed_ips' => 'Allowed IPs',
        'allowed_ips_hint' => 'Optional. When set, the key only works from these addresses.',
        'scopes' => 'Scopes',
        'scopes_hint' => 'Only permissions you hold yourself can be granted. Every call is re-checked against your live permissions.',
        'select_all' => 'Select all',
    ],

    'actions' => [
        'create' => 'Create key',
        'create_heading' => 'Create MCP key',
        'delete' => 'Revoke',
        'delete_heading' => 'Revoke MCP key',
        'delete_description' => 'The key stops working immediately. Any assistant using it loses access to this server.',
    ],

    'notifications' => [
        'created' => 'MCP key created',
        'created_body' => 'Copy the token now, it is not shown again.',
        'deleted' => 'MCP key revoked',
        'no_scopes' => 'Select at least one scope.',
    ],

    'token' => [
        'heading' => 'Your new MCP key',
        'warning' => 'This is the only time the token is shown. Store it in your MCP client now.',
        'token' => 'Token',
        'endpoint' => 'Endpoint',
    ],
];
