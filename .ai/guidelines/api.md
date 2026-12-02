# Contrato da API

- Todas as rotas ficam sob `/api/v1` (`routes/api.php`, grupo `v1`).
- Respostas de sucesso via API Resources. Erros no **formato padrão do Laravel** (`message` e, na validação, `errors`). Rotas `api/*` sempre respondem JSON.
- **Todas as mensagens ao cliente da API são em português** (`APP_LOCALE=pt_BR`). Validação e paginação vêm de `lang/pt_BR`; ao criar um campo novo, acrescente o nome amigável dele em `attributes`, em `lang/pt_BR/validation.php`. Os erros 401, 403, 404, 405 e 429 são padronizados em `App\Exceptions\ApiErrorResponses` (só `{ "message": "..." }`, sem pilha de execução e sem nome de classe interna). Erros de regra de negócio lançam `BusinessRuleException` (422 com `message`) e a mensagem é escrita em português.
- **Toda listagem é paginada.** Padrão de **15** itens por página. O cliente controla com `per_page`, com **máximo de 100**. Valide no FormRequest da listagem: `per_page` inteiro, `min:1`, `max:100`, e use `$request->integer('per_page', 15)`.
- Listagens aceitam filtro e busca por query string, validados no `IndexXRequest` e aplicados no `IndexXService`.
- Status: 201 em criação, 200 em leitura e atualização, 204 em remoção sem corpo.
- **409** para conflito de estado: `SeatUnavailableException` (`message` e `seat_ids`) quando um assento já está ocupado ou disputado, e `ConflictException` (só `message`) quando a operação não cabe no estado atual (ex.: confirmar uma reserva vencida ou cancelada).
- Quem não está autenticado recebe **401**, nunca um redirecionamento (a API não tem tela de login), mesmo num `GET` sem `Accept: application/json`.
- O **webhook de pagamento** não usa o login do cliente: autentica pelo middleware `AuthenticatePaymentWebhook` (token do `.env` ou login de admin) e roda **antes** do route model binding. Ele aparece na documentação com esquema de segurança próprio (`webhookToken`).
- Recursos de outro cliente (reservas e ingressos) respondem **404**, para não vazar que existem.

## Documentação interativa (OpenAPI)

- A documentação é gerada pelo **Scramble** a partir do código, sem anotações manuais pesadas. Tela com "Try it" em `/docs/api` (ex.: `http://localhost:8000/docs/api`) e especificação em `/docs/api.json`. Para testar rotas protegidas, faça login em `POST /api/v1/auth/login` e cole o token no campo Authentication (Bearer).
- A segurança é automática: rotas com middleware `auth:*` aparecem protegidas por Bearer e as demais ficam abertas. A exceção é o webhook de pagamento, marcado com o esquema `webhookToken` em `AppServiceProvider::registerApiDocs()`.
- Toda rota nova **nasce documentada**. O Scramble já lê as rotas, os FormRequests e os Resources, então escreva:
  - no controller, um docblock em português com **resumo** na primeira linha, uma **descrição** das regras que importam (permissão, bloqueios, efeitos) e, quando a resposta não for um Resource simples, `@response array{...}`;
  - nos FormRequests, um comentário `/** ... */` sobre cada regra que precise de explicação (limites, formato, unicidade), com `@example` quando ajudar;
  - nos Resources, tipos claros no `toArray()`.
- Depois de criar ou alterar uma rota, abra `/docs/api` e confira o resultado. O teste `tests/Feature/Docs/ApiDocsTest.php` garante que a documentação gera e que a segurança por rota está correta.
- O Scramble só fica acessível em ambiente local (gate `viewApiDocs`) e está instalado como dependência de desenvolvimento.
