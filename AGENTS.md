<!-- graphify-rules-start (managed by `graphify init`) -->
## Use Graphify before grep

This repository is indexed by Graphify: a code graph over its call, dependency, and test structure, exposed through a connected Graphify MCP server. Before reaching for grep or reading files, use the Graphify tools your MCP client lists (their exact names and descriptions are in the server's tool list) for what the graph knows and a text search does not:

- find where a symbol, function, or class is defined (instead of grepping for it)
- understand how something works, or where a behavior is handled
- find who calls a function, or what it calls
- see what a change affects (its blast radius) and which tests cover it
- map a file's dependencies and dependents

Fall back to grep or file reads only for what the graph does not model: literal string or comment matches, non-indexed files, or reading a file you have already located. If no Graphify tools are listed, check the MCP server connection.
<!-- graphify-rules-end -->
## Graphify neste repositorio

Regras do projeto (dominio, multi-tenancy, pagamentos, testes): leia `CLAUDE.md`.

- `repository_id`: `veddibrasil/veddi` (este sistema) ou `veddibrasil/veddi-landing` (site, termos e privacidade). O workspace tem os dois, entao informe sempre.
- Se as ferramentas nao aparecerem, o servidor e `https://api.graphify.com/mcp` (no Claude, o conector "Graphify"); `setup_status` diz o que falta.
- O grafo indexa a branch `main`; o trabalho acontece na `dev`. Compare o `commitSha` da resposta com `git rev-parse HEAD` e, quando diferir, rode `git diff --name-only <commitSha> HEAD`: para esses arquivos (e os nao commitados) leia o codigo atual. Arquivo que so existe na `dev` nao aparece no grafo.
- Zero chamadores nao quer dizer que nao ha: chamada por variavel ou `app(...)` costuma ficar de fora (ex.: `CartOptionPricing::resolve`). Antes de mudar assinatura ou comportamento, confirme com busca textual.
- Rotas por string, nomes de componente Livewire, `wire:click`, Blade e chaves de config: use busca textual.
- Dos documentos, o grafo so indexa o `README.md`: leia `docs/` e `CLAUDE.md` direto.
