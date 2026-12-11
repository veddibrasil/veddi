# Plano: manter posição, foco automático e rolagem até a seção certa

Data: 10/12/2026. Base: branch `dev` com as alterações locais ainda não commitadas.

## 0. Situação (10/12/2026): implementado, sem commit

Todas as fases foram feitas e conferidas no navegador (`tests/Browser/navegacao/`), em `npm run test:js` e no Pest completo. A seção 4 descreve o comportamento **anterior**.

| Parte | Onde |
|---|---|
| Sidebar | `resources/js/admin/sidebar-scroll.js` |
| Foco, Enter, avanço, erro, paginação, salvar sem pular para o topo | `resources/js/admin/focus-flow.js` (regras em `focus-rules.js`) |
| Voltar para a lista | `resources/js/admin/list-memory.js` |

Diferenças em relação ao plano original:

- Não foi criado o trait `RevealsSection`: `x-reveal` na view resolve sem mudar o PHP.
- Os redirects para a própria tela continuam; o JavaScript guarda e repõe a rolagem.
- "Voltar" para a lista não exigiu mudar as views: a regra é "vim de criar, editar ou detalhe desta lista".
- Paginação: um view composer em `AppServiceProvider` desliga o salto para o topo da página.

Como usar em tela nova: `x-reveal` (ou `x-reveal="editingId"`) no formulário que abre; `x-enter-next="$wire.save()"` no container; `data-then-next` em campo que já tem Enter próprio e deve avançar; `x-advance-at="8"` ou `x-advance-at.card` em campo de tamanho fixo.

Exceção à regra do Enter: transferência entre filiais e registro de perda só avançam de campo; confirmar exige clique.

Não conferido: aparelho de verdade (teclado do celular, leitor de código de barras, totem).

## 1. Objetivo

O usuário nunca precisa procurar onde estava nem onde continuar:

1. Ao trocar de tela, o menu lateral mantém o item marcado **e a rolagem onde estava**.
2. Ao terminar um campo, o cursor vai para o próximo.
3. Ao salvar, errar, abrir um formulário, mudar de etapa ou ser redirecionado, a tela rola até a seção certa.
4. Ao voltar para uma lista, filtros, página e posição continuam iguais.

## 2. Método e limites

- Revisão guiada pela skill `web-design-guidelines` (regras de foco, formulários, navegação e estado) e pela leitura do código. Essas regras não tratam de restauração de rolagem; essa parte vem do código do Livewire 4.4.5 instalado.
- **Análise estática.** Nada foi reproduzido no navegador. Os itens marcados com "validar" precisam ser confirmados na Fase 0.

## 3. O que já funciona (não mexer)

| Área | Situação |
|---|---|
| Item marcado na sidebar | O Flux já aplica `wire:current.ignore` quando há `:current`, então as subtelas continuam marcadas. |
| Abas da filial e do estoque | Centralizam a aba atual (`branch-nav`, `stock-nav`, `section-tabs`). |
| PDV | Foco e atalhos já tratados em `resources/js/admin/pdv-app.js` e `_split-parts.blade.php`. |
| Chat | Histórico rola até a última mensagem; telefone, código e nome já recebem foco. |
| Totem | Teclado próprio mantém o campo ativo visível (`kiosk.js:330`). |
| Cadastro público | Foco no primeiro campo de cada etapa. |
| Totens (painel) | `Kiosks/Index.php:556` rola até o formulário. É o padrão a generalizar. |

## 4. Diagnóstico

### 4.1 Sidebar perde a rolagem

`resources/views/layouts/app/sidebar.blade.php`: o `flux:sidebar sticky` é o elemento que rola (`overflow-y-auto`). A cada `wire:navigate` ele é substituído por um novo, que começa no topo. Não há `@persist`, `wire:navigate:scroll` nem JavaScript próprio. Nos carregamentos completos (redirect sem `navigate`) acontece o mesmo.

### 4.2 Voltar para a lista perde o contexto

- `components/admin/page-header.blade.php`: "Voltar" aponta para a rota limpa, sem filtros nem página.
- Redirects após salvar também vão para a rota limpa (ex.: `Products/Form.php:1261`).
- Paginadas sem filtro na URL: `SuperAdmin/Users/Index`, `SuperAdmin/Marketing/Templates/Index`, `Admin/Products/Pauses`. `Admin/Orders/Index` tem 4 filtros e só 1 propriedade `#[Url]` (conferir quais faltam).
- Paginação usa o padrão `scrollTo = 'body'`: vai ao topo da página, não ao início da lista.
- Botão voltar do navegador: validado na implementação, já restaura a rolagem. Nada a fazer.

### 4.3 Salvar recarrega e joga para o topo

`redirect()` sem `navigate: true` para a própria tela: `CompanySettings.php:176`, `DeliverySettings.php:284` e `:362`, `ServiceCharges.php:117`, `Branches/Form.php:281`, `WhatsAppSettings.php:173`. Também `SuperAdmin/Companies/Form.php:416` e `Products/Form.php:1256-1261`.

### 4.4 Erro de validação fica fora da tela

Não existe rotina de "ir até o primeiro erro". Em formulários longos (produto, entrega, empresa, dados fiscais) o botão fica embaixo, o erro em cima, e parece que nada aconteceu. A guideline pede foco no primeiro erro ao enviar.

### 4.5 Formulário abre fora da área visível

`edit()` só preenche propriedades e o formulário aparece no topo ou no fim da página, sem rolar nem focar: categorias (`categories/index.blade.php:21`), cupons, impressoras, usuários (novo e vincular), entradas, perdas, funções, tributação em lote, ficha técnica.

### 4.6 Enter não faz nada na maioria dos formulários

Há cerca de 600 campos nas views e só 23 `wire:submit` (31 botões `type="submit"`). Telas como produto, entradas, itens, empresa, entrega, cupons e filial salvam por `wire:click`, sem `<form>`. Enter não salva nem avança.

### 4.7 Campos de tamanho fixo não avançam

| Campo | Onde | Próximo |
|---|---|---|
| CEP (chat) | `chat-app.js:195-209` preenche o endereço e não move o foco | Número; se o ViaCEP falhar, Rua |
| CEP (filial) | `branches/form.blade.php:99-116` | Número |
| CEP (titular do cartão) | `components/onboarding/card-fields.blade.php`, `_credit-card-fields.blade.php` | Número do endereço |
| Cartão: número, validade, CVV | `card-fields`, `_credit-card-fields` | campo seguinte |
| CPF no totem | `kiosk.js`, `press()` | telefone, quando houver |
| Código de verificação do chat | `order-chat.blade.php:882` | enviar ao completar |

### 4.8 Etapas sem foco ou rolagem

- Chat: `REGISTER_EMAIL`, `REGISTER_ADDRESS`, `CHECKOUT_COUPON`, `CHECKOUT_DELIVERY_ADDRESS`, `CHECKOUT_NOTES`, `CHECKOUT_CPF` e `PAYMENT_CARD_FORM` não focam o primeiro campo. Validar também se o painel inferior volta ao topo na troca de etapa.
- Assistentes (primeiros passos, campanha de e-mail): validar se a troca de etapa leva ao título da etapa.
- Abas das integrações (iFood, 99Food, Keeta): validar se erro ou aviso em outra aba fica visível.

## 5. Regras de comportamento (padrão único)

**Rolagem**
- Trocar de tela pelo menu: conteúdo no topo, sidebar onde estava.
- Voltar para a lista: mesma página, filtros e posição.
- Salvar na mesma tela: não mexer na rolagem; mostrar a confirmação visível.
- Abrir formulário ou trocar de etapa: rolar até o título dele.
- Link com `#âncora`: rolar até a seção, com `scroll-margin-top`.
- Respeitar `prefers-reduced-motion`.

**Foco**
- Formulário aberto por ação do usuário: focar o primeiro campo.
- Erro ao enviar: rolar e focar o primeiro campo inválido.
- No celular, só abrir o teclado quando digitar é a única ação da etapa.
- Nunca roubar o foco por causa de `wire:poll`, broadcast ou `wire:model.live`.

**Enter e avanço automático**
- Formulário curto (até 3 campos): Enter envia.
- Formulário longo: Enter vai ao próximo campo; no último, salva. `enterkeyhint="next"` / `"done"`.
- Avanço sem Enter **somente** em campo de tamanho fixo, com o cursor no fim, digitando (não apagando).
- Nunca avançar em telefone (10 ou 11 dígitos), nome, preço ou quantidade.
- Ignorar `textarea`, select ou combobox aberto, composição de teclado (`isComposing`) e **campos de leitor de código de barras** (o leitor envia Enter).

## 6. Fases

### Fase 0: linha de base (pequena)
- Reproduzir cada item da seção 4 no navegador, desktop e celular, com banco SQLite descartável (nunca o `.env` real; receita em `tests/Browser/kiosk/README.md`).
- Confirmar os itens "validar".
- Saída: lista de telas com comportamento atual e esperado.

### Fase 1: sidebar (pequena, é o exemplo do pedido)

Novo `resources/js/admin/sidebar-scroll.js`, importado em `app.js`:

```js
const KEY = 'veddi:sidebar-scroll';
const sidebar = (root = document) => root.querySelector('.veddi-sidebar');

function save() {
    const el = sidebar();
    if (el) sessionStorage.setItem(KEY, String(el.scrollTop));
}

function restore() {
    const el = sidebar();
    if (!el) return;
    el.scrollTop = Number(sessionStorage.getItem(KEY) ?? 0);

    // Chegou por link direto: garante que o item atual aparece.
    const current = el.querySelector('[data-flux-sidebar-item][data-current]');
    if (!current) return;
    const box = el.getBoundingClientRect();
    const item = current.getBoundingClientRect();
    if (item.top < box.top || item.bottom > box.bottom) {
        el.scrollTop += item.top - box.top - (box.height - item.height) / 2;
    }
}

document.addEventListener('livewire:navigating', (event) => {
    save();
    event.detail.onSwap(restore); // antes de pintar, sem piscar
});
window.addEventListener('pagehide', save);
document.addEventListener('DOMContentLoaded', restore);
```

Por que não `@persist`: a sidebar mostra dados que mudam (contador de conciliação, empresa atual, guia, sino escondido no PDV). Persistida, ficaria desatualizada.

Aceite: rolar até "Configurações", clicar, a sidebar fica no mesmo lugar e o item marcado. Testar também recarregar a página, voltar do navegador, gaveta no celular, super admin e o menu recolhido.

### Fase 2: utilitários de foco e rolagem (base das próximas)

Novo `resources/js/admin/focus-flow.js` (usado pelo painel, super admin e chat):

1. `reveal(id)`: rola até a seção e foca o primeiro campo. No PHP, um trait `RevealsSection` com `$this->dispatch('reveal', id: '...')`, substituindo o `setTimeout` de `Kiosks/Index.php`.
2. **Primeiro erro:** `Livewire.interceptMessage` e, após o render, quando a ação for um envio (ignorar `$set`, `$commit`, `$sync`), procurar `[aria-invalid="true"], [data-field-error]` no componente e rolar/focar com `block: 'center'`, para a barra fixa não cobrir. Abrir seção ou aba que esconda o campo. Marcar com `data-field-error` os erros feitos à mão.
3. Diretiva Alpine `x-enter-next` para o container do formulário, com as exceções da seção 5.
4. Diretiva `x-advance-at="8"` para campo de tamanho fixo.

### Fase 3: formulários do painel (maior volume)

Ordem por uso:

| Lote | Telas | O que aplicar |
|---|---|---|
| 3a | Produto, categorias, cupons, filial, entrega | `x-enter-next`, `reveal` no editar, primeiro erro, CEP → número |
| 3b | Estoque: itens, entradas, perdas, contagem, fornecedores, ficha técnica | idem; contagem: Enter salva a linha e foca a próxima (`count.blade.php:196`); entrada: após adicionar item, voltar ao seletor |
| 3c | Pedido (endereço, nota fiscal), usuários, funções, totens, impressoras, mesas, taxa de serviço | `reveal` e primeiro erro |
| 3d | Empresa, dados fiscais, tributação em lote, integrações, WhatsApp | seção correta após salvar; abas com `#[Url]` |
| 3e | Super admin: empresas, campanhas, templates, automações, segmentos | idem |

Para os redirects da seção 4.3: preferir ficar na tela (aviso, sem recarregar). Quando o redirect for necessário, usar `navigate: true` com `#âncora` da seção. Conferir em cada um por que recarrega hoje antes de trocar.

### Fase 4: voltar para a lista
- `#[Url]` nos filtros que faltam.
- Guardar em `sessionStorage` a última URL (com query) e o `scrollY` de cada lista; "Voltar", "Cancelar" e o redirect pós-salvar usam essa URL e restauram a posição.
- Destacar por um instante a linha editada ou criada.
- Paginação: `links(data: ['scrollTo' => '#lista-...'])`.

### Fase 5: fluxos do cliente e cadastro
- Chat: foco nas etapas da seção 4.8, CEP → número (ou rua), Enter entre os campos do endereço, painel no topo a cada etapa.
- Cadastro e assinatura: cartão número → validade → CVV, CEP → número.
- Totem: CPF completo → telefone. Sem outras mudanças.
- PDV: sem mudanças; garantir que os utilitários novos não rodem sobre os atalhos dele.

## 7. Testes

- Playwright em `tests/Browser/navegacao/`: posição da sidebar após navegar; foco no primeiro erro; CEP → número; voltar mantendo filtro e rolagem; Enter do leitor de código não pula campo.
- Pest: filtros novos em `#[Url]` e eventos `reveal` disparados.
- Passada manual no celular (teclado cobrindo botão, barras fixas).

## 8. Riscos

| Risco | Proteção |
|---|---|
| Leitor de código de barras pular campo ou salvar sem querer | excluir esses campos de `x-enter-next` e testar PDV, entradas e contagem |
| Enter salvando formulário pela metade | em formulário longo, só salva no último campo |
| Foco roubado por atualização automática | agir só em resposta a envio ou clique |
| Teclado do celular cobrindo conteúdo | foco automático só em etapa de digitação |
| Avanço automático atrapalhar correção | só com cursor no fim e digitando |
| Árvore com muitas alterações não commitadas | commitar ou separar o trabalho atual antes; um commit por fase |

## 9. Decisões a confirmar

1. Em formulário longo, Enter vai ao próximo campo (**recomendado**) ou salva?
2. Após salvar um cadastro (produto, cupom), voltar para a lista na mesma posição (**recomendado**) ou permanecer no formulário?
3. No chat pelo celular, abrir o teclado automaticamente nas etapas de um campo só (**recomendado**, como já é no telefone e nome) ou nunca?

## 10. Ordem sugerida

Fase 0 → 1 → 2 → 3a → 4 → 5 → 3b a 3e. As fases 1 e 2 já resolvem a maior parte do incômodo percebido.
