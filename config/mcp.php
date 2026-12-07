<?php

return [
    // Path the MCP endpoint is served from. Clients connect to <panel url>/<path>.
    'path' => env('MCP_PATH', 'api/mcp'),

    // Prefix of every generated MCP key. Used to recognise our tokens quickly.
    'token_prefix' => 'pmcp_',

    // Length of the public identifier and of the secret part of a token.
    'identifier_length' => 16,
    'secret_length' => 40,

    // Allow passing the key as a `?key=` query parameter. Some MCP clients can
    // only configure a URL and no headers. Off by default because URLs end up
    // in logs and browser history.
    'allow_query_token' => env('MCP_ALLOW_QUERY_TOKEN', false),

    // Maximum number of bytes read_file will return before it errors out.
    'max_file_read_bytes' => env('MCP_MAX_FILE_READ_BYTES', 512 * 1024),

    // How often last_used_at is written back to the database, in seconds.
    'last_used_throttle' => 60,

    // OAuth sign-in for AI apps (ChatGPT, Claude, Gemini, ...). The panel acts as
    // the authorization server; APP_URL is the issuer.
    'oauth' => [
        'enabled' => env('MCP_OAUTH_ENABLED', true),

        // Path prefix of the authorize, token, register and revoke endpoints.
        'path' => 'mcp/oauth',

        // Lifetimes in seconds. A grant ends when its refresh token goes unused
        // for refresh_ttl, and in any case grant_ttl after the user allowed it.
        'code_ttl' => 120,
        'access_ttl' => 3600,
        'refresh_ttl' => 30 * 86400,
        'grant_ttl' => 90 * 86400,

        // A refresh token that was just rotated may be presented again for this
        // many seconds (parallel requests) and gets the same new tokens back.
        'refresh_grace' => 30,

        // Registered clients that never got a code are removed after this many
        // seconds, clients whose grants are all gone after inactive_client_ttl.
        // When a cap is reached the oldest unused registration makes room.
        'unused_client_ttl' => 3600,
        'inactive_client_ttl' => 30 * 86400,
        'max_clients' => 1000,
        'max_unused_clients_per_ip' => 20,
        'max_redirect_uris' => 10,

        // Requests per minute per IP address.
        'register_rate' => 10,
        'token_rate' => 60,
        'authorize_rate' => 60,

        // App URL schemes accepted as redirect URIs besides https and loopback
        // http. Reverse domain schemes such as com.example.app are always allowed.
        'custom_schemes' => ['cursor', 'vscode', 'vscode-insiders', 'windsurf'],
    ],
];
