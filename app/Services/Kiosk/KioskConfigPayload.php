<?php

namespace App\Services\Kiosk;

use App\Models\Branch;
use App\Models\Kiosk;
use App\Models\PaymentTerminal;
use App\Support\Modules\ModuleAccess;

/**
 * Estado que o totem aplica sem reiniciar (heartbeat): o que está aberto, quais formas de pagamento
 * estão aptas de verdade agora e se o aparelho deve mostrar "fora do ar".
 */
class KioskConfigPayload
{
    /** @return array<string, mixed> */
    public function for(Kiosk $kiosk): array
    {
        $branch = Branch::withoutGlobalScopes()->where('company_id', $kiosk->company_id)->find($kiosk->branch_id);
        $methods = $this->availableMethods($kiosk, $branch);
        $open = $branch !== null && $branch->active && $branch->isOpen();

        return [
            'kiosk_id' => $kiosk->id,
            'open' => $open,
            'online' => $methods !== [] && $branch !== null,
            'methods' => $methods,
            'idle_reset_seconds' => max(30, (int) $kiosk->idle_reset_seconds),
            'payment_wait_seconds' => (int) $kiosk->payment_wait_seconds,
            'pix_wait_seconds' => (int) $kiosk->pix_wait_seconds,
            'printer_mode' => $kiosk->printer_mode,
        ];
    }

    /**
     * Formas aptas agora. Sem nenhuma, o totem não abre ("Fora do ar"); só o cartão falhando
     * esconde só o botão do cartão.
     *
     * @return array<int, string>
     */
    public function availableMethods(Kiosk $kiosk, ?Branch $branch): array
    {
        if ($branch === null) {
            return [];
        }

        $methods = [];

        if ($kiosk->acceptsMethod(Kiosk::METHOD_CARD) && $this->cardReady($kiosk)) {
            $methods[] = Kiosk::METHOD_CARD;
        }

        // Pix: na maquininha do totem quando há uma conectada; sem ela, QR na tela.
        if ($kiosk->acceptsMethod(Kiosk::METHOD_PIX)
            && ($this->cardReady($kiosk) || $this->screenPixReady($branch))) {
            $methods[] = Kiosk::METHOD_PIX;
        }

        if ($kiosk->acceptsMethod(Kiosk::METHOD_COUNTER)) {
            $methods[] = Kiosk::METHOD_COUNTER;
        }

        return $methods;
    }

    /** Pix com QR na tela: precisa do contato da cobrança (Vindi) e do Pix online ligado na filial. */
    public function screenPixReady(Branch $branch): bool
    {
        return self::branchCanChargePix($branch)
            && in_array('pix_online', $branch->paymentMethodsFor('chat', 'pickup'), true);
    }

    /**
     * O totem só coleta nome e CPF: a Vindi recusa a cobrança Pix sem contato (422 person_contacts.value),
     * então o telefone da filial (DDD + 8/9 dígitos) é o contato. Filial sem ele não oferece Pix.
     */
    public static function branchCanChargePix(Branch $branch): bool
    {
        return in_array(strlen(preg_replace('/\D/', '', (string) $branch->phone)), [10, 11], true);
    }

    /** Maquininha conectada: módulo PDV, terminal ativo e vinculado, da mesma filial e vinculado a este totem. */
    public function cardReady(Kiosk $kiosk): bool
    {
        if (! $kiosk->payment_terminal_id) {
            return false;
        }

        $company = $kiosk->company;

        if (! $company || ! app(ModuleAccess::class)->has((int) $kiosk->branch_id, 'pdv')) {
            return false;
        }

        $terminal = PaymentTerminal::withoutGlobalScopes()
            ->where('company_id', $kiosk->company_id)
            ->find($kiosk->payment_terminal_id);

        return $terminal !== null
            && filled($terminal->external_terminal_id)
            && $terminal->status === PaymentTerminal::STATUS_ACTIVE
            && (int) $terminal->branch_id === (int) $kiosk->branch_id;
    }
}
