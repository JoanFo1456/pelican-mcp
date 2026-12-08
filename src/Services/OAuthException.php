<?php

namespace JoanFo\Mcp\Services;

use Exception;
use Illuminate\Http\JsonResponse;

class OAuthException extends Exception
{
    public function __construct(
        public readonly string $error,
        public readonly string $description,
        public readonly int $status = 400,
    ) {
        parent::__construct($description);
    }

    public function toResponse(): JsonResponse
    {
        return new JsonResponse(
            ['error' => $this->error, 'error_description' => $this->description],
            $this->status,
            ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache'],
        );
    }
}
