# Navegação, foco e rolagem (Playwright)

Confere no navegador o comportamento de `docs/plano-navegacao-foco-scroll.md`. Usa o mesmo ambiente isolado de `tests/Browser/layout/README.md` (SQLite descartável em `$SC`, servidor na porta 8765). **Nunca rode contra o `.env` de verdade.**

Com o ambiente criado, semeado e o servidor no ar:

```bash
# paginacao.cjs precisa de uma lista com mais de uma página
sqlite3 $SC/ui.sqlite "with recursive n(i) as (select 1 union all select i+1 from n where i<40) insert into product_categories (company_id,name,sort_order,active,created_at,updated_at) select 1,'Cat '||i,i+10,1,datetime('now'),datetime('now') from n;"

for f in sidebar formularios listas paginacao chat avanco; do node tests/Browser/navegacao/$f.cjs; done
```

Cada script imprime `OK`/`NOK` por verificação e o total no fim. O login tem limite por minuto: se um script parar sem imprimir o total, rode-o sozinho. Erros de WebSocket no console são esperados (o ambiente não sobe o Reverb).

As regras puras (quando avançar, quando ir ao erro, o que é tela filha) têm teste em `tests/JavaScript/focus-rules.test.mjs` (`npm run test:js`).
