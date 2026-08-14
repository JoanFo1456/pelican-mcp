<?php

namespace Joanfo\Mcp\Mcp;

use RuntimeException;

/**
 * Thrown by tools for problems the model can act on (bad arguments, server
 * offline, ...). The endpoint turns these into a tool result with isError set
 * rather than a JSON-RPC protocol error, which is what the MCP spec asks for.
 */
class McpToolException extends RuntimeException {}
