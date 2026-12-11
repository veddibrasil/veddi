# VEDDI: guia de integração da API de pedidos (atendimento por WhatsApp)

Este guia é para quem integra um bot ou uma plataforma de atendimento por WhatsApp com um restaurante da VEDDI. Com a API você lê a loja e o cardápio, cota o carrinho, cria o pedido e acompanha cada etapa até a entrega. O pedido chega no painel da loja com aceite, alarme e impressão, igual aos pedidos do chat.

- Documentação completa: `/docs/api`. Especificação OpenAPI: recurso `veddi://docs/openapi` ou `/api/v1/openapi.yaml`.
- Autenticação: header `Authorization: Bearer vdk_...`. A chave é gerada pelo restaurante no painel e identifica a empresa. A filial (`branch_id`) vai em cada chamada.
- Limites: 120 chamadas por minuto por chave. Criar pedido, cancelar e gerar Pix têm limite de 30 por minuto.

## Fluxo do atendimento

1. **Loja e filial:** use `get_store_info` (ou `GET /company`) para obter as filiais e o `branch_id`. Se houver mais de uma filial, pergunte ao cliente qual delas.
2. **Loja aberta?** Consulte `get_branch_status`. Se `can_order_now=false`, informe o motivo e a próxima abertura (`next_opening_at`). Se `can_schedule=true`, ofereça agendamento: os horários livres saem de `get_branch_hours` com `date`.
3. **Cardápio:** use `get_menu` (ou `search_products`). Só aparecem itens que podem ser vendidos agora. Use sempre `effective_price`.
4. **Montar cada item:** respeite os grupos de opção:
   - em cada grupo, a quantidade total escolhida fica entre `min` e `max`;
   - `required=true` exige escolha;
   - grupo `fixed=true` não é enviado;
   - opção com `available=false` não é oferecida.
5. **Modalidade:**
   - `delivery`: peça o endereço completo. Envie latitude e longitude se o cliente compartilhou a localização. A taxa sai de `calculate_delivery_fee`.
   - `pickup`: o cliente retira no balcão.
6. **Pagamento:** as formas aceitas vêm de `get_payment_methods`.
   - `cash`: dinheiro. Pergunte se precisa de troco e envie `change_for`.
   - `card_on_receipt`: maquininha na entrega ou na retirada.
   - `pix_on_receipt`: Pix na entrega ou na retirada.
   - `pix_online`: o cliente paga antes. Exige CPF (`customer.tax_id`), e a resposta traz o copia e cola.
7. **Cotação:** `quote_cart` devolve itens, subtotal, entrega, desconto e total. Se `valid=false`, explique `errors[].message` ao cliente e ajuste o carrinho.
8. **Confirmação:** mostre o resumo ao cliente (itens, opções, endereço, forma de pagamento e total) e espere o "sim".
9. **Pedido:** chame `create_order` com:
   - `idempotency_key` único por pedido;
   - `confirmed_total` igual ao total confirmado.
   Se voltar `price_changed`, mostre a cotação nova (`error.details.quote`) e confirme de novo.
10. **Acompanhar:** o pedido começa aguardando o aceite da loja. Os webhooks avisam cada etapa:
    - `order.accepted`
    - `order.status_changed` (preparing, ready, out_for_delivery, delivered)
    - `order.paid`
    - `order.cancelled`
    - `order.payment_expired`

    Repasse cada etapa ao cliente.

## Regras

- **Nunca informe preço, taxa, desconto ou total que não veio da cotação.** O servidor ignora qualquer preço enviado.
- Não ofereça cupom que o cliente não citou. `list_coupons` inclui cupons de uso restrito da loja.
- Cancelamento (`cancel_order`) só funciona antes do aceite da loja. Depois disso, oriente o cliente a falar com a loja.
- Pix vencido gera o evento `order.payment_expired`. Gere outro Pix com `regenerate_pix` se o cliente ainda quiser o pedido.
- Mantenha a mesma `idempotency_key` ao repetir uma chamada que falhou por rede ou timeout. Assim o pedido não duplica.
- As mensagens de erro (`error.message`) estão em português e podem ser repassadas ao cliente.

## Erros

O formato é `{"error": {"code": "...", "message": "...", "details": {...}}}`. A lista completa de códigos está no recurso `veddi://meta` (`error_codes`). Os mais comuns:

| Código | O que fazer |
|---|---|
| `branch_closed` / `branch_paused` | Informe o motivo e a próxima abertura. Ofereça agendamento se houver. |
| `product_unavailable` / `insufficient_stock` | Ofereça outro item. |
| `invalid_options` | Corrija as opções conforme `min`/`max` do grupo. |
| `delivery_out_of_area` / `below_minimum` | Ofereça retirada ou peça mais itens. |
| `coupon_invalid` | Explique o motivo e siga sem o cupom. |
| `tax_id_required` | Peça o CPF para Pix online ou ofereça pagar na entrega. |
| `price_changed` | Mostre a cotação nova e confirme de novo. |
| `order_not_cancellable` | A loja já aceitou: o cliente deve falar com a loja. |
