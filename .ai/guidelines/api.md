# Contrato da API

- Todas as rotas ficam sob `/api/v1` (`routes/api.php`, grupo `v1`).
- Respostas de sucesso via API Resources. Erros no **formato padrão do Laravel** (`message` e, na validação, `errors`; status 401, 403, 404, 422). Rotas `api/*` sempre respondem JSON.
- **Toda listagem é paginada.** Padrão de **15** itens por página. O cliente controla com `per_page`, com **máximo de 100**. Valide no FormRequest da listagem: `per_page` inteiro, `min:1`, `max:100`, e use `$request->integer('per_page', 15)`.
- Listagens aceitam filtro e busca por query string, validados no `IndexXRequest` e aplicados no `IndexXService`.
- Status: 201 em criação, 200 em leitura e atualização, 204 em remoção sem corpo.
- Toda rota nova precisa estar documentada (o que faz, o que recebe e o que devolve).
