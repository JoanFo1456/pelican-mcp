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

    'oauth' => [
        'title' => 'Connect an app',
        'heading' => '":app" wants to manage a server',
        'unverified' => 'The app chose this name itself. Only continue if you started this connection.',
        'redirect' => 'You will be sent back to',
        'loopback' => 'This app runs on your own computer. Any program on it could use this address, so only allow apps you trust.',
        'signed_in_as' => 'Signed in as :user.',
        'pick_server' => 'Pick the one server this app may use:',
        'no_servers' => 'None of your servers can be connected. MCP must be enabled for the server and you need permission to create MCP keys on it.',
        'server' => 'Server:',
        'change' => 'change',
        'permissions' => 'Allow the app to:',
        'revoke_hint' => 'You can disconnect the app at any time on the server\'s MCP page.',
        'destructive' => '(can delete or overwrite data)',
        'allow' => 'Allow',
        'deny' => 'Deny',
        'expired' => 'This sign-in request expired or was already used. Start again from the app.',
        'error_title' => 'Cannot connect this app',
        'error_hint' => 'Go back to the app and try connecting again.',
        'type' => 'Type',
        'type_oauth' => 'App sign-in',
        'type_key' => 'Key',
        'connection_help' => 'Apps that support sign-in, such as ChatGPT and Claude, only need the endpoint URL: they open the panel so you can pick the server and permissions.',
    ],

    'token' => [
        'heading' => 'Your new MCP key',
        'warning' => 'This is the only time the token is shown. Store it in your MCP client now.',
        'token' => 'Token',
        'endpoint' => 'Endpoint',
    ],
];
