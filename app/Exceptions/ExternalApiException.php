<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;
use Throwable;

/**
 * Erro de negócio da API de pedidos (e do MCP): código estável que o sistema externo trata,
 * mensagem pronta para o cliente final e detalhes opcionais. Formato único:
 * {"error": {"code": "...", "message": "...", "details": {...}}}.
 */
class ExternalApiException extends RuntimeException
{
    /** @param  array<string, mixed>  $details */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 422,
        public readonly array $details = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /** @param  array<string, mixed>  $details */
    public static function response(string $code, string $message, int $status, array $details = []): JsonResponse
    {
        return response()->json(['error' => array_filter([
            'code' => $code,
            'message' => $message,
            'details' => $details ?: null,
        ], fn ($value) => $value !== null)], $status);
    }

    public function render(): JsonResponse
    {
        return self::response($this->errorCode, $this->getMessage(), $this->status, $this->details);
    }

    /** @return array{code: string, message: string, details?: array<string, mixed>} */
    public function toArray(): array
    {
        return array_filter([
            'code' => $this->errorCode,
            'message' => $this->getMessage(),
            'details' => $this->details ?: null,
        ], fn ($value) => $value !== null);
    }
}
