<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessCardTerminalEvent;
use App\Models\CardTerminalEvent;
use App\Services\Fiscal\FiscalRecipient;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Webhook único do ConnectTEF (um por parceiro). Só valida, persiste e enfileira: responde 2xx em
 * segundos, como o contrato exige. Sem token configurado, recusa tudo (fail closed).
 */
class ConnectTefWebhookController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $expected = (string) config('connecttef.webhook_token', '');
        $bearer = (string) Str::of((string) $request->header('Authorization'))->after('Bearer ');

        if ($expected === '' || ! hash_equals($expected, $bearer)) {
            Log::channel('payments')->warning('ConnectTEF webhook: token inválido', ['ip' => $request->ip()]);

            return response()->json(['erro' => 'unauthorized'], 401);
        }

        $eventId = (string) $request->header('X-ConnectTEF-Event-Id', '');
        $body = $request->json()->all();
        $type = (string) ($body['tipo'] ?? '');

        if ($eventId === '' || $eventId !== (string) ($body['id'] ?? '') || $type === '' || strlen($eventId) > 120 || strlen($type) > 60) {
            Log::channel('payments')->warning('ConnectTEF webhook: envelope inválido', ['ip' => $request->ip()]);

            return response()->json(['erro' => 'invalid_envelope'], 400);
        }

        $dados = is_array($body['dados'] ?? null) ? $body['dados'] : [];
        $reference = Str::limit((string) ($dados['referencia'] ?? ''), 64, '');
        $document = FiscalRecipient::normalizeDocument((string) ($dados['documentoCliente'] ?? ''));

        try {
            $event = CardTerminalEvent::query()->create([
                'provider' => 'connecttef',
                'event_id' => $eventId,
                'type' => $type,
                'reference' => $reference !== '' ? $reference : null,
                'document' => $document !== '' ? Str::limit($document, 14, '') : null,
                'payload' => $body,
                'received_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            // Reentrega do mesmo evento: já está na caixa de entrada.
            return response()->json(['ok' => true, 'duplicate' => true]);
        }

        ProcessCardTerminalEvent::dispatch($event->id)->onQueue('critical');

        return response()->json(['ok' => true]);
    }
}
