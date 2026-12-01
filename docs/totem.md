# Totem de autoatendimento

Guia de operação e desenvolvimento. O desenho completo e as decisões de produto estão em `docs/plano-totem-autoatendimento.md`; este arquivo descreve o que **está implementado** e o que falta.

## Como funciona

O totem é mais um canal de pedido (`OrderChannel::Totem`, `order_type=pickup`), preso a um aparelho e a uma filial. O cliente monta o pedido na tela, paga (cartão na maquininha dedicada, Pix na tela ou "pagar no caixa") e recebe uma **senha de retirada** por filial e dia. O pedido só vai para a cozinha/bar **depois de pago**.

Fluxo da tela: atração → consumo (aqui/levar) → cardápio → sugestões → revisão → dados (nome/CPF) → pagamento → espera (cartão/Pix) → senha.

## Onde está cada coisa

| O quê | Onde |
|---|---|
| Canal e regras de canal | `app/Enums/OrderChannel.php` (totem **não** é marketplace) |
| Aparelho, tokens, pareamento | `app/Models/Kiosk*.php`, `app/Services/Kiosk/KioskPairingService.php`, `app/Http/Middleware/EnsureKioskDevice.php` (persistente no Livewire) |
| Rotas | `routes/web.php`, prefixo `/totem` (`totem` é slug reservado): `/totem/parear`, `/totem`, `/totem/api/heartbeat` |
| Tela do cliente | `app/Livewire/Kiosk/KioskApp.php`, `resources/views/livewire/kiosk/kiosk-app.blade.php`, `resources/css/kiosk.css`, `resources/js/kiosk/kiosk.js` |
| Tema (cores da empresa, contraste) | `app/Services/Kiosk/KioskTheme.php` |
| Cardápio e cotação do carrinho | `app/Services/Kiosk/KioskCatalog.php` (cache `kiosk:menu:*`, invalidado por `MenuCache`) |
| Criar pedido e cobrar | `app/Services/Kiosk/KioskOrderService.php` |
| Senha de retirada | `app/Services/Kiosk/PickupCodeGenerator.php` (`pickup_code_sequences`, por filial e dia local) |
| "Pedido pago" → cozinha | `app/Services/Kiosk/KioskPaidHandler.php` (idempotente por `orders.kiosk_released_at`) |
| Expiração do não pago | `app/Jobs/ExpireKioskOrdersJob.php` (a cada 2 min) |
| Alerta de totem offline | `php artisan kiosk:report-offline` (a cada 5 min) |
| Painel do lojista | `/admin/kiosks` (`app/Livewire/Admin/Kiosks/Index.php`), só `company_admin` |
| Módulo pago | `AddonModulePricing::MODULES['kiosk']`, `config/kiosk.php` |

## Implantação de um totem

1. Super Admin ativa **Módulo Totem** na empresa (e, se precisar de mais que 3 totens, ajusta o limite). Cartão ainda exige o módulo PDV.
2. Em **Produtos**, liberar cada produto em "Disponível no Totem" (nasce desligado) e marcar os que sugerem venda extra.
3. Em **Totens**, cadastrar o totem: filial, formas de pagamento, maquininha dedicada (se cartão), PIN e mensagens.
4. **Gerar código de pareamento** e digitar no aparelho em `/totem/parear`. O código vale 15 min, é de uso único e aparece uma vez.
5. Pré-requisito da cozinha: a tela do Veddi precisa estar aberta e pareada numa estação com QZ Tray para imprimir a via de produção (o totem não imprime a cozinha sozinho).

Maquininha dedicada: some do seletor do PDV, só pode estar em **um** totem e precisa ser da **mesma filial** e estar `active`.

## Regras que não podem quebrar

- preço e total só no servidor; o aparelho nunca escolhe maquininha, filial nem canal (`KioskApp` guarda tudo em `#[Locked]`);
- pedido do totem só vai para cozinha/impressão **depois de pago e uma vez só** (`KioskPaidHandler`); `NewOrderPlaced::printOnArrival` é falso para totem não pago;
- `OrderChannel::isMarketplace()` nunca inclui o totem; filtros/relatórios têm canal próprio ("Totem");
- desistência no cartão nunca vira "não pagou" sozinha: fica `cancel_requested`/`needs_review` e a conciliação decide; cobrança de cartão aberta nunca é cancelada pelo job de expiração;
- uma cobrança de cartão aberta por totem (lock no `kiosks`); parcelamento desligado (forma fixa, `parcelas=1`);
- Pix exige CPF válido; QR vencido = pedido cancelado (estoque volta) + **pedido novo com a mesma senha**; Pix pago depois do cancelamento cai no estorno automático existente (`ProcessVindiWebhook`, `$closed`);
- "pagar no caixa" é `payment_on_delivery=true`: o operador recebe em `Pedidos › Confirmar pagamento`, escolhe a forma e **precisa de caixa aberto**;
- token do aparelho (sha256 no banco), PIN, código de pareamento, CPF e telefone nunca vão para log;
- consultas fora de request usam `withoutGlobalScopes()` com `company_id` explícito.

## Operação extra

- **Fila do caixa:** `Pedidos › Totem — caixa` (`/admin/kiosks/caixa`) lista pedidos aguardando pagamento no balcão, com a senha em destaque; o recebimento é no pedido (Confirmar pagamento, forma escolhida, caixa aberto).
- **Impressão da senha** (`printer_mode=smartpos`): `PrintKioskTicketJob` envia texto ASCII de largura fixa (`CONNECTTEF_PRINT_WIDTH`, padrão 32) ao `/v1/print-jobs` depois do pedido pago. O formato do `base64` ainda é **A CONFIRMAR** com o ConnectTEF (teste de bancada). Falha só marca `orders.kiosk_ticket_status` (`sent|printed|failed`); `impressao.*` nunca toca o financeiro.
- **Defesa fiscal:** cartão aprovado com forma fora de crédito/débito (Pix/voucher da máquina) ou com parcelas no totem vira `needs_review`, alerta `critical` e trava a NFC-e automática do pedido (`fiscal_auto_skip`).
- **Menu administrativo no aparelho:** toque longo (3 s) no logo da atração → PIN (validado no servidor; 5 erros bloqueiam 15 min e alertam). Mostra status e recarrega o cardápio.

- **Cobrança do módulo:** a tela `Assinatura` tem o card "Módulo Totem" (ativar com cartão, cancelar). Entra na mesma fatura Asaas, cobra o proporcional e, ao cancelar, desativa os totens da empresa.
- **Heartbeat:** o aparelho web avisa `/totem/api/heartbeat` a cada 60 s (painel mostra online/offline; `kiosk:report-offline` alerta).
- **E2E:** `tests/Browser/kiosk/` (Playwright; ver README) cobre o fluxo completo e audita alvos de toque em 4 formatos.

## Pendências (não implementado)

- **K0 (hardware/fornecedor):** formato do `print-jobs` do ConnectTEF, tempo máximo da operação na máquina, `comprovante.visualizar=false` na L400, Pix `17` na NFC-e (Focus), validade real do QR Pix (Vindi).
- **Impressão `device`** (impressora do aparelho, SDK Gertec/Elgin) e app Android (K7); painel de senhas (K8).
- **NFC-e de Pix no totem:** testar a forma `17` na homologação da Focus antes de prometer.
- Protótipo revisado com lojista e leigos (K1.5), teste de usabilidade (K6), cupom e observação por produto no totem, idiomas EN/ES, cobrança de teste R$ 0,01 no menu administrativo.
