<?php

namespace Ikidnapmyself\AiCostTracker\Usage;

use Illuminate\Http\Client\Response;
use JsonSerializable;
use Psr\Http\Message\ResponseInterface;

trait ReadsResponses
{
    /**
     * A response body as an array: a decoded array, an HTTP response, a JSON string or a plain object.
     *
     * @return array<mixed>|null
     */
    private function body(mixed $response): ?array
    {
        $decoded = match (true) {
            is_array($response) => $response,
            $response instanceof Response => $response->json(),
            $response instanceof ResponseInterface => json_decode((string) $response->getBody(), true),
            is_string($response) => json_decode($response, true),
            $response instanceof JsonSerializable, is_object($response) => json_decode((string) json_encode($response), true),
            default => null,
        };

        return is_array($decoded) ? $decoded : null;
    }

    private function int(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
