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
];
