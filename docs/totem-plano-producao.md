# Totem: plano para produção

Atualizado em 01/12/2026. Parte do que está implementado (`docs/totem.md`) e do desenho original (`docs/plano-totem-autoatendimento.md`). Este arquivo só lista o que falta para o módulo ir ao ar, em ordem, com critério de pronto. Prazos são estimativas, não compromissos.

## 1. Onde estamos

**Pronto e testado:** fluxo completo da tela (atração até a senha), pagamento por cartão (ConnectTEF), Pix na tela (Vindi) e "pagar no caixa" (recebido em PDV > Comandas), liberação única para cozinha/impressão (`KioskPaidHandler`), expiração de pedidos não pagos, pareamento, PWA, painel de senhas da TV, painel do lojista, cobrança do módulo, heartbeat e alerta de totem offline. 101 testes Pest do totem passam e a auditoria de layout em 8 tamanhos de tela (1024x600 a 2160x3840) não acusa corte, sobreposição ou alvo menor que 64 px.

**Corrigido na revisão de 01/12:** revisão e sugestões em 1024x600, teclado e rodapé em 720x1280, `newQr` abrindo segundo pedido se o Pix fosse pago na corrida, Pix oferecido em filial sem telefone, e erros do Livewire (500/419/401/sem rede) que abriam modal ou `confirm()` nativo no aparelho.

**Ainda não é produção porque:** a branch `feat/totem-autoatendimento` está empilhada sobre a integração da maquininha, que também não foi para a `main`, e faltam validações que dependem de hardware, fornecedor e SEFAZ (seções 3 a 5).

## 2. Fase 0: levar o código à produção (sem ligar para nenhum cliente)

Ordem importa: o totem depende da maquininha.

1. **Revisar e mesclar a integração da maquininha** (`feat/maquininha-camada-1`, plano em `docs/plano-integracao-maquininha.md`). Pendências conhecidas dela que afetam o totem: webhook com token vazio (recusa tudo), CNPJ das credenciadoras além da Rede, Super Admin > Maquininhas.
2. **Mesclar `feat/totem-autoatendimento`** em `dev` e depois `main`. Há 19 commits à frente da `main`; as migrations do totem vêm junto com as da maquininha:
   - `2026_11_28_000001` a `000004` (detalhes de cartão e tabelas da maquininha);
   - `2026_11_30_000001` (remove colunas de cobrança da maquininha);
   - `2026_11_30_000002` (colunas do totem em tabelas existentes), `000003` (tabelas do totem), `000004` (`branches.queue_display_token`).
   Rodar `migrate` **antes** do código novo (regra do projeto) e conferir em staging com cópia do banco, não só em sqlite.
3. **Variáveis no Cloud:** `CONNECTTEF_BASE_URL`, `CONNECTTEF_API_KEY`, `CONNECTTEF_WEBHOOK_TOKEN` (obrigatório, vazio recusa todo webhook) e `CONNECTTEF_PRINT_WIDTH` se a bobina não for de 32 colunas. Confirmar `APP_URL` público (a Vindi recusa `url_notification` com host local).
4. **Agendador e fila:** conferir que `expire-kiosk-orders` (a cada 2 min) e `kiosk:report-offline` (a cada 5 min) aparecem em `schedule:list` e que a fila `default` tem worker. O job de impressão `PrintKioskTicketJob` usa a fila `default`.
5. **Build de assets:** `npm run build` inclui `kiosk.css` e `kiosk.js` (já estão nos `input` do `vite.config.js`). Depois do deploy, abrir `/totem/parear` e conferir que o CSS carrega.
6. **Mensagens no Discord:** o canal `discord` recebe alertas críticos do totem (PIN bloqueado, cartão em revisão, totem offline). Confirmar que o webhook de produção está configurado.

**Pronto quando:** staging sobe com as migrations, `php artisan test` não regride fora do que já falhava por ambiente (view compilada com caminho `/var/www/html`) e o parear/pedido "pagar no caixa" funciona em staging.

## 3. Fase 1: bancada de hardware (K0), 1 semana, em paralelo à Fase 0

Precisa de uma maquininha real de teste por adquirente que o primeiro cliente usa, o aparelho do totem e acesso ao suporte do ConnectTEF.

| # | Teste | Critério de pronto | Se falhar |
|---|---|---|---|
| H1 | Cobrança crédito e débito com a maquininha dedicada | Aprovada chega por webhook em até poucos segundos e o pedido libera cozinha uma vez | Corrigir mapeamento; sem isso não há cartão no piloto |
| H2 | Cliente desiste na maquininha e volta à tela | Pedido fica `cancel_requested`/`needs_review`, nunca "não pagou" sozinho | Ajustar tempo de espera na tela |
| H3 | Maquininha sem resposta (rede caiu, aparelho desligado) | Tela vai para "procure um atendente", conciliação mostra a cobrança | Documentar procedimento do gerente |
| H4 | Nova cobrança com operação pendente no mesmo aparelho | Documentar: fila ou rejeição | A trava "uma cobrança por totem" já cobre; só registrar |
| H5 | Rede L400: `comprovante.visualizar=false` evita a espera do operador? | Cliente não precisa tocar na maquininha depois de aprovar | Aceitar a tela final e orientar na tela do totem |
| H6 | Impressão da senha (`print-jobs`): enviar texto ASCII de 32 colunas | Papel sai legível, sem caracteres estranhos, com corte | Testar ESC/POS ou imagem; se nada servir, piloto **sem** impressão e senha só na tela |
| H7 | Webhook `impressao.falhou` | Pedido marca `failed` e o painel avisa | Ajustar leitura defensiva |

Perguntas por escrito ao ConnectTEF: formato e tamanho máximo do `base64` do `print-jobs`, tempo máximo da operação na máquina, comportamento com cliente que sai, resposta do FAQ de autoatendimento e quais adquirentes eles recomendam para totem.

**Decisão ao fim da fase:** modo de impressão do piloto (`none` com senha na tela, ou `smartpos` validado).

## 4. Fase 2: Pix e fiscal, 3 a 5 dias, em paralelo

1. **Vindi:** em sandbox, medir a validade real do QR Pix e o prazo do estorno do Pix pago depois do prazo da tela. Registrar no `docs/totem.md`.
2. **NFC-e de Pix:** a Focus não lista a forma `17` na documentação e o código envia só `numero_autorizacao` para cartão. A Receita do RS exige o `endToEndId` do Pix dinâmico no campo `cAut` desde 01/07/2024 (fonte pública do RS; outros estados variam). Passos:
   - perguntar à Focus se o schema aceita `17` e como enviar o `endToEndId`;
   - ver se a Vindi devolve o `endToEndId` no webhook; se não devolver, não há como cumprir e o piloto deve sair **sem NFC-e automática para Pix**;
   - testar em homologação da SEFAZ do estado do cliente piloto e confirmar com o contador.
3. **NFC-e de cartão:** já tem proteção (forma fora de crédito/débito trava a emissão). Rodar uma emissão de cartão do totem em homologação.
4. **Decidir CPF na nota:** hoje é opcional, exceto no Pix (obrigatório). Confirmar que isso atende o estado do piloto.

**Pronto quando:** existe uma resposta escrita (Focus, Vindi ou contador) para cada item, e a configuração do piloto reflete o que foi aprovado (nota automática ligada ou desligada para totem).

## 5. Fase 3: aparelho e instalação

1. **Escolher o aparelho do piloto.** O PWA roda em Chrome/Edge/Safari, mas **não impede o cliente de sair do app**. Opções, da mais segura para a mais simples:
   - totem com modo quiosque de fábrica (SK210/MK15 aparecem como compatíveis no CPlug; confirmar o modo quiosque de cada um);
   - tablet Android com app de quiosque (Fully Kiosk ou fixação de tela) e **supervisão do lojista**;
   - nenhuma delas é segura contra vandalismo ou roubo sem o app nativo (K7).
2. **Tela mínima suportada:** 1024x600 em escala normal funciona depois da correção, mas 10" com `ui_scale` 1,4 ainda rola em pagamento e espera. Orientar o lojista a manter a escala 1,0 abaixo de 15".
3. **Tela 4K em retrato (2160x3840):** a interface não ocupa a tela (`ui_scale` máximo 1,4). Para totem de 32" ou mais, usar o zoom do navegador/DPR do aparelho até haver escala maior. Só vale tratar se o primeiro cliente tiver esse formato.
4. **Roteiro de instalação** (já em `docs/totem.md`): ativar módulo, liberar produtos em "Disponível no Totem", cadastrar totem (filial **com telefone**, formas de pagamento, maquininha dedicada, PIN), gerar código, parear **dentro do app instalado**, travar o aparelho.
5. **Pré-requisitos do lojista:** tela do Veddi aberta e pareada numa estação com QZ Tray para imprimir a via da cozinha; caixa aberto no PDV para receber "pagar no caixa"; impressora/painel de senhas se quiser a TV.
6. **Fonte de internet:** a Nunito vem de `fonts.bunny.net`. Se o piloto tiver internet instável, hospedar a fonte localmente (melhoria pequena).

## 6. Fase 4: piloto supervisionado (K6), 2 semanas, 1 ou 2 lojistas

**Antes de ligar:**
- checklist H1 a H7 e a Fase 2 concluídos;
- escolher lojistas com maquininha de adquirente já testada na bancada, filial com telefone cadastrado e operador treinado;
- plano de contingência impresso no balcão: "totem fora do ar, pedir no caixa" (o totem já mostra isso quando nenhuma forma de pagamento está apta).

**Durante:** acompanhar todo dia nas primeiras 48 h e depois 2 vezes por semana:
- pedidos em `needs_review` (cartão aprovado sem cliente, pagamento tardio de Pix);
- estornos automáticos de Pix pós-cancelamento;
- pedidos de caixa vencidos (limite de 3 abertos por totem por 20 min pode travar "pagar no caixa" em horário de pico: ajustar `max_open_counter_orders`);
- totens offline (alerta no Discord);
- falhas de impressão (`orders.kiosk_ticket_status = failed`);
- erros de tela no log (o aviso "Algo deu errado" só aparece para o cliente depois de um erro real do servidor).

**Métricas para decidir:** taxa de conclusão (pedido criado e pago), tempo médio do pedido, pedidos abandonados por forma de pagamento, tickets de suporte por semana.

**Critério de go/no-go para abrir a outros clientes:**
- zero cobrança dupla e zero cartão aprovado sem pedido entregue sem explicação;
- menos de 5% de pedidos em revisão manual;
- NFC-e emitida corretamente para cartão (e para Pix, se foi decidido);
- operador do lojista consegue resolver `needs_review` sem ligar para você.

**Plano de volta atrás (rollback), sem deploy:**
1. desligar o módulo na empresa (Super Admin) ou desativar o totem em `/admin/kiosks`, o que revoga o acesso do aparelho;
2. pedidos aguardando pagamento seguem as regras de expiração, e cobrança de cartão aberta nunca é cancelada pelo sistema;
3. se o problema for de código, reverter o deploy; as migrations do totem são aditivas e não precisam ser desfeitas.

## 7. Fase 5: depois do piloto (não bloqueia o início)

Priorizar conforme o que o piloto mostrar.

- **App Android nativo (K7):** modo quiosque real (device owner), impressora do aparelho (`printer_mode=device`, SDK Gertec/Elgin), início no boot, atualização remota. Maior ganho de segurança e de impressão; depende de cadastro no portal Gertec e de aparelho em mãos antes de estimar.
- **Acessibilidade:** modo de alcance (baixar a parte de cima da tela para cadeirante), ampliação e navegação por áudio, como o McDonald's. Checar a norma brasileira aplicável antes de prometer conformidade.
- **Impressão da senha para "pagar no caixa":** hoje só imprime depois de pago (`PrintKioskTicketJob` exige `kiosk_released_at`) e o cliente precisa guardar a senha da tela. Imprimir um comprovante "pague no caixa" antes do pagamento.
- **Pix por aproximação (NFC)** e outros leitores, se o mercado do cliente pedir.
- **Painel de senhas:** som ou voz de chamada.
- **Produto:** idiomas EN/ES, cupom, observação por produto, cobrança de teste de R$ 0,01 no menu administrativo.
- **Reset por inatividade na tela de falha:** deixa o pedido segurando estoque até o job cancelar (10 min). Aceitável; liberar o pedido no reset é melhoria pequena.

## 8. Decisões que dependem de você

1. **Primeiro cliente piloto e a maquininha/adquirente dele**: define o que testar na bancada.
2. **Impressão no piloto:** com `smartpos` (se H6 passar) ou sem impressão.
3. **Nota fiscal para Pix no piloto:** automática, manual ou desligada (depende da Fase 2).
4. **Aparelho do piloto** e quem supervisiona a instalação.
5. **Preço e comunicação:** o módulo está em R$ 199,00 por mês por empresa, com limite de 3 totens. Confirmar antes de vender.
6. **Ordem de merge com a maquininha:** mesclar a integração da maquininha primeiro ou levar as duas juntas num único deploy.

## 9. Resumo da ordem

| Quando | O quê |
|---|---|
| Semana 1 | Fase 0 (merge, migrations em staging, variáveis) em paralelo com Fase 1 (bancada) e Fase 2 (Pix/fiscal) |
| Semana 2 | Fase 3 (aparelho e instalação) e ajustes que a bancada pedir; decisão go/no-go do piloto |
| Semanas 3 e 4 | Fase 4: piloto supervisionado em 1 ou 2 lojas |
| Depois | Fase 5 conforme os dados do piloto; K7 (app nativo) se o piloto confirmar a necessidade |
