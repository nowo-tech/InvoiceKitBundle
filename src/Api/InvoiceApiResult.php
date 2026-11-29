<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Api;

/**
 * The answer of one call, the same shape on HTTP and for agent tools: an HTTP status, a JSON-ready body and headers.
 * Success: `{"data": …}` (lists add `{"meta": {"page", "per_page", "total"}}`). Error:
 * `{"error": {"code", "message", "details"?}}` (details: `errors` field => key, `missing` list, `retry_after`).
 */
final readonly class InvoiceApiResult
{
    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $headers
     */
    public function __construct(public int $status, public array $body, public array $headers = [])
    {
    }

    /**
     * A success.
     *
     * @param array<string, mixed>|list<mixed> $data
     * @param array<string, mixed>|null        $meta
     */
    public static function ok(array $data, int $status = 200, ?array $meta = null): self
    {
        return new self($status, $meta === null ? ['data' => $data] : ['data' => $data, 'meta' => $meta]);
    }

    /**
     * An error.
     *
     * @param array<string, mixed>  $details
     * @param array<string, string> $headers
     */
    public static function error(int $status, string $code, string $message, array $details = [], array $headers = []): self
    {
        $error = ['code' => $code, 'message' => $message];
        if ($details !== []) {
            $error['details'] = $details;
        }

        return new self($status, ['error' => $error], $headers);
    }

    /**
     * Whether it is a success.
     */
    public function isOk(): bool
    {
        return $this->status < 400;
    }
}
