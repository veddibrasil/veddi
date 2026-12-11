<?php

namespace App\Services\ExternalApi;

use App\Exceptions\ExternalApiException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/** Converte exceções do framework para o formato de erro da API de pedidos. */
class ApiErrorRenderer
{
    public static function render(Throwable $e): ?JsonResponse
    {
        return match (true) {
            $e instanceof ValidationException => ExternalApiException::response(
                'validation_failed', 'Dados inválidos.', 422, ['fields' => $e->errors()],
            ),
            $e instanceof ModelNotFoundException, $e instanceof NotFoundHttpException => ExternalApiException::response(
                'not_found', 'Recurso não encontrado.', 404,
            ),
            $e instanceof ThrottleRequestsException => tap(ExternalApiException::response(
                'rate_limited', 'Muitas requisições. Aguarde e tente de novo.', 429,
            ), fn (JsonResponse $response) => $response->withHeaders($e->getHeaders())),
            $e instanceof HttpExceptionInterface => ExternalApiException::response(
                $e->getStatusCode() === 403 ? 'forbidden' : 'http_error',
                $e->getMessage() ?: 'Requisição recusada.',
                $e->getStatusCode(),
            ),
            config('app.debug') => null,
            default => ExternalApiException::response('internal_error', 'Erro inesperado. Tente de novo em instantes.', 500),
        };
    }
}
