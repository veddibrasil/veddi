<?php

namespace App\Mcp\Tools;

use App\Exceptions\ExternalApiException;
use App\Services\ExternalApi\ApiContext;
use App\Services\ExternalApi\ApiErrorRenderer;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Throwable;

/**
 * Base das ferramentas do servidor MCP. Cada ferramenta só chama os mesmos services da API
 * (nunca reimplementa regra) e devolve `{"data": ...}`; erros saem como
 * `{"error": {code, message, details}}`, iguais aos da API, com isError=true.
 */
abstract class ApiTool extends Tool
{
    /** Ferramentas que criam/cancelam pedido ou geram Pix contam no limite de pedidos da chave. */
    protected bool $countsAsOrderWrite = false;

    abstract protected function run(Request $request): mixed;

    public function handle(Request $request): Response|ResponseFactory
    {
        try {
            if ($this->countsAsOrderWrite) {
                $this->throttleOrderWrite();
            }

            return Response::structured(['data' => $this->run($request)]);
        } catch (Throwable $e) {
            return Response::error(json_encode(['error' => $this->errorFor($e)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
    }

    /** @return array<string, mixed> */
    private function errorFor(Throwable $e): array
    {
        if ($e instanceof ExternalApiException) {
            return $e->toArray();
        }

        $response = ApiErrorRenderer::render($e);

        if ($response === null || $response->getStatusCode() >= 500) {
            report($e);
            Log::channel('external_api')->error('MCP: erro inesperado na ferramenta', ['tool' => $this->name(), 'exception' => $e::class]);

            return ['code' => 'internal_error', 'message' => 'Erro inesperado. Tente de novo em instantes.'];
        }

        return $response->getData(true)['error'];
    }

    private function throttleOrderWrite(): void
    {
        $key = 'external-api-mcp-orders|'.app(ApiContext::class)->credential()->id;
        $limit = max(1, (int) config('external_api.order_rate_limit', 30));

        if (RateLimiter::tooManyAttempts($key, $limit)) {
            throw new ExternalApiException('rate_limited', 'Muitas requisições. Aguarde e tente de novo.', 429, [
                'retry_after' => RateLimiter::availableIn($key),
            ]);
        }

        RateLimiter::hit($key, 60);
    }
}
