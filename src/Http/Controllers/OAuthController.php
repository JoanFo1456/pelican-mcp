<?php

namespace JoanFo\Mcp\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use JoanFo\Mcp\Services\OAuthException;
use JoanFo\Mcp\Services\OAuthService;

/**
 * Discovery documents and the machine facing OAuth endpoints. None of these
 * use the session, so they sit outside the web middleware group.
 */
class OAuthController
{
    public function __construct(private readonly OAuthService $oauth) {}

    public function resourceMetadata(): JsonResponse
    {
        return $this->metadata($this->oauth->protectedResourceMetadata());
    }

    public function serverMetadata(): JsonResponse
    {
        return $this->metadata($this->oauth->authorizationServerMetadata());
    }

    public function register(Request $request): JsonResponse
    {
        $metadata = $request->isJson() ? $request->json()->all() : null;

        if (!is_array($metadata) || $metadata === [] || array_is_list($metadata)) {
            return (new OAuthException('invalid_client_metadata', 'Send the client metadata as a JSON object.'))->toResponse();
        }

        try {
            $client = $this->oauth->register($metadata, $request->ip());
        } catch (OAuthException $exception) {
            return $exception->toResponse();
        }

        return new JsonResponse($this->oauth->registrationResponse($client), Response::HTTP_CREATED, ['Cache-Control' => 'no-store']);
    }

    public function token(Request $request): JsonResponse
    {
        try {
            $tokens = $this->oauth->token($this->input($request));
        } catch (OAuthException $exception) {
            return $exception->toResponse();
        }

        return new JsonResponse($tokens, Response::HTTP_OK, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
    }

    public function revoke(Request $request): Response
    {
        $this->oauth->revoke($this->input($request));

        return new Response('', Response::HTTP_OK, ['Cache-Control' => 'no-store']);
    }

    /**
     * Body parameters only, never the query string. Clients that still send
     * their client_id through HTTP Basic auth are accepted as public clients.
     *
     * @return array<mixed>
     */
    private function input(Request $request): array
    {
        $input = $request->isJson() ? $request->json()->all() : $request->request->all();

        if (!isset($input['client_id']) && is_string($request->getUser()) && $request->getUser() !== '') {
            $input['client_id'] = urldecode($request->getUser());
        }

        return $input;
    }

    /** @param  array<string, mixed>  $data */
    private function metadata(array $data): JsonResponse
    {
        return new JsonResponse($data, Response::HTTP_OK, ['Cache-Control' => 'public, max-age=300'], JSON_UNESCAPED_SLASHES);
    }
}
