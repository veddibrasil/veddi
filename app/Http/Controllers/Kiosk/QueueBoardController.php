<?php

namespace App\Http\Controllers\Kiosk;

use App\Http\Controllers\Controller;
use App\Services\Kiosk\QueueBoard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * Painel de senhas da TV (sem login, link secreto por filial). Controller fino: o token é resolvido
 * no QueueBoard e qualquer token inválido, revogado ou de módulo desligado responde 404.
 */
class QueueBoardController extends Controller
{
    public function show(string $token, QueueBoard $board): Response
    {
        $branch = $board->resolve($token);

        // App instalado com link antigo abre aqui: explicar em vez do 404 padrão.
        if (! $branch) {
            return response()->view('kiosk.queue-board-gone', [], 404)->withHeaders($this->privateHeaders());
        }

        return response()->view('kiosk.queue-board', [
            'company' => $branch->company,
            'branch' => $branch,
            'token' => $token,
            'snapshot' => $board->snapshot($branch),
            'pollSeconds' => (int) config('kiosk.queue_board.poll_seconds'),
        ])->withHeaders($this->privateHeaders());
    }

    public function data(string $token, QueueBoard $board): JsonResponse
    {
        $branch = $board->resolve($token) ?? abort(404);

        return response()->json($board->snapshot($branch))->withHeaders($this->privateHeaders());
    }

    /** O token está na URL: nada de cache compartilhado nem Referer para outros sites. */
    private function privateHeaders(): array
    {
        return [
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
        ];
    }
}
