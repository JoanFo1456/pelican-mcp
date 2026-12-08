<?php

namespace JoanFo\Mcp\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use JoanFo\Mcp\Mcp\McpContext;
use JoanFo\Mcp\Mcp\McpServer;

class McpController
{
    public function __construct(private readonly McpServer $server) {}

    /**
     * The single Streamable HTTP endpoint. Accepts one JSON-RPC message or a
     * batch of them and answers with JSON.
     */
    public function handle(Request $request, McpContext $context): JsonResponse|Response
    {
        $payload = $request->json()->all();

        if (!is_array($payload) || $payload === []) {
            return $this->json($this->server->error(null, McpServer::ParseError, 'The request body must be a JSON-RPC message.'), $context, 400);
        }

        // A batch is a plain list of messages, a single call is an object.
        $isBatch = array_is_list($payload);
        $messages = $isBatch ? $payload : [$payload];

        $responses = [];
        foreach ($messages as $message) {
            if (!is_array($message)) {
                $responses[] = $this->server->error(null, McpServer::InvalidRequest, 'Each JSON-RPC message must be an object.');

                continue;
            }

            $response = $this->server->handle($message, $context);

            if ($response !== null) {
                $responses[] = $response;
            }
        }

        // Only notifications: nothing to answer with.
        if ($responses === []) {
            return $this->withHeaders(new Response('', Response::HTTP_ACCEPTED), $context);
        }

        return $this->json($isBatch ? $responses : $responses[0], $context);
    }

    /**
     * Clients may open a GET stream for server initiated messages. This server
     * never sends any, so the spec allows refusing it.
     */
    public function stream(): Response
    {
        return new Response('', Response::HTTP_METHOD_NOT_ALLOWED, ['Allow' => 'POST, DELETE']);
    }

    /**
     * Session teardown. Sessions are not persisted server side, so this is a
     * no-op that keeps well behaved clients happy.
     */
    public function end(): Response
    {
        return new Response('', Response::HTTP_NO_CONTENT);
    }

    /** @param  array<mixed>  $data */
    private function json(array $data, McpContext $context, int $status = 200): JsonResponse
    {
        return $this->withHeaders(new JsonResponse($data, $status), $context);
    }

    /**
     * @template T of JsonResponse|Response
     *
     * @param  T  $response
     * @return T
     */
    private function withHeaders(JsonResponse|Response $response, McpContext $context): JsonResponse|Response
    {
        // No Mcp-Session-Id header: this server keeps no state between calls, so
        // clients should not try to resume or terminate a session.
        $response->headers->set('MCP-Protocol-Version', McpServer::LatestProtocolVersion);
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('X-MCP-Server-Uuid', $context->server->uuid);

        return $response;
    }
}
