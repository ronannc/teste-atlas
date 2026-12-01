# Spec: Eventos

Status: **aprovada**

## 1. Objetivo

Permitir que organizadores cadastrem e gerenciem seus eventos, que clientes consultem o catálogo para comprar, e que o admin veja tudo. O mapa de assentos de cada evento (setores e assentos) está na spec `setores-e-assentos`. A reserva e a compra estão em `reserva-e-checkout`.

Acesso e roles estão em `acesso-e-perfis`. As regras transversais estão em `.ai/guidelines/`.

## 2. Regras de negócio

1. Todo evento pertence a **um organizador** (`organizer_id`).
2. O **organizador** cadastra eventos para si, e vê, edita e remove **só os próprios**. O **admin** faz tudo, em qualquer evento. O **cliente** só consulta (leitura).
3. Todas as rotas exigem login, inclusive a consulta do cliente.
4. O **cliente** enxerga **todos** os eventos de **todos** os organizadores (é o catálogo), **sem filtro de data por padrão**. Todos os filtros da listagem (nome, local, data) são **opcionais**. Organizador e admin seguem o escopo da role.
5. **Datas:** `starts_at` (início do evento) deve estar no futuro ao criar. `sales_open_at` (abertura da venda) deve ser **anterior** a `starts_at`, e pode estar no passado. Tudo é gravado em UTC e trafega em ISO 8601. Essa relação entre as datas é **regra de negócio aplicada no service** (`ValidateEventDatesService`, no cadastro e na atualização, sobre o estado final do evento) e não uma constraint do banco; responde 422 no campo `sales_open_at`.
6. **O prazo da reserva temporária é um só para o sistema todo**, e não um campo do evento: `config/reservations.php`, lido de `RESERVATION_TTL_MINUTES` no `.env` (padrão 10 minutos). Cada reserva grava o próprio `expires_at` na criação, então mudar o prazo não afeta reservas em andamento. O uso fica na spec `reserva-e-checkout`.
7. A venda é considerada **aberta** de `sales_open_at` até `starts_at`. A resposta traz `sales_status`: `upcoming` (ainda não abriu), `open` (aberta) ou `closed` (o evento já começou).
8. **Depois que a venda abre, o evento fica travado:** só `name`, `description` e `venue` podem mudar. `starts_at` e `sales_open_at` ficam congelados, porque mudá-los no meio de uma venda relâmpago altera as regras de quem já está disputando assentos.
9. **Remoção:** só **antes da abertura da venda**. Remove também os setores e assentos do evento. Depois de aberta a venda, o evento não pode ser removido.
10. Na criação por **admin**, é obrigatório informar `organizer_id` de um usuário com a role `organizer`. Quando quem cria é um organizador, qualquer `organizer_id` enviado é ignorado e vale o dele.
11. Um organizador **não pode ser removido enquanto tiver evento em aberto** (`starts_at` no futuro). Eventos que já aconteceram não bloqueiam e ficam preservados como histórico, porque a remoção do organizador é soft delete. Essa trava é implementada junto com esta spec.
12. Erros de regra de negócio (evento travado, remoção bloqueada) respondem **422** com `message`.
13. A listagem é paginada (15 por padrão, `per_page` até 100).

## 3. Permissões

Permissions (formato `recurso.ação`):

| Permission | Quem tem | O que habilita |
|---|---|---|
| `events.view-any` | `customer` (e admin, via `Gate::before`) | ver qualquer evento e listar o catálogo |
| `events.manage-own` | `organizer` (e admin) | criar eventos e ver, editar e remover os **próprios** |

| Ação | Admin | Organizador | Cliente |
|---|---|---|---|
| Listar | todos | só os próprios | catálogo (todos os eventos) |
| Ver um evento | qualquer | só o próprio | qualquer |
| Cadastrar | sim, informando `organizer_id` | sim, para si | não |
| Editar | qualquer | só o próprio | não |
| Remover | qualquer | só o próprio | não |

A `EventPolicy` (model `Event`) combina permission e posse: `view` libera quem tem `events.view-any` ou quem tem `events.manage-own` e é o dono; `update` e `delete` exigem `events.manage-own` e ser o dono. O `RolePermissionSeeder` ganha essas duas permissions e as atribui às roles.

Outro organizador acessando um evento que não é dele recebe **403**.

## 4. Endpoints

Prefixo `/api/v1`, todos com `auth:sanctum`. Controller: `EventController` (`index`, `store`, `show`, `update`, `destroy`).

### `GET /events`

O escopo vem da role: admin vê tudo, organizador vê os próprios, cliente vê o catálogo de todos os eventos.

Query (todos os filtros são opcionais e nenhum é aplicado por padrão): `search` (parte do nome ou do local), `starts_from` e `starts_to` (datas, filtram `starts_at`), `organizer_id` (só admin), `sort` (`name`, `starts_at`, `sales_open_at` ou `created_at`; padrão `starts_at`), `direction` (padrão `asc`), `page` e `per_page` (1 a 100; padrão 15).

- **200**: lista paginada de `EventResource`. **403** / **422**.

### `POST /events` (admin ou organizador)

| Campo | Regra |
|---|---|
| `name` | obrigatório, texto, máx. 255 |
| `description` | opcional, texto, máx. 5000 |
| `venue` | obrigatório, texto, máx. 255 (local do evento) |
| `starts_at` | obrigatório, data e hora, no futuro |
| `sales_open_at` | obrigatório, data e hora, anterior a `starts_at` |
| `organizer_id` | **obrigatório só para admin**: usuário com a role `organizer` |

- **201**: `EventResource`. **403** / **422**.

### `GET /events/{event}`

- **200**: `EventResource`. **403**: organizador acessando evento de outro. **404**: id inexistente.

### `PATCH /events/{event}` (admin ou dono)

Todos os campos são opcionais, mas ao menos um deve vir. Mesmas regras da criação, e `starts_at` e `sales_open_at` continuam consistentes entre si (o início deve ser futuro e posterior à abertura da venda).

- **200**: `EventResource`. **403** / **404** / **422**.
- **422** (`message`): venda já aberta e o pedido altera `starts_at` ou `sales_open_at`.

### `DELETE /events/{event}` (admin ou dono)

- **204**: evento removido, com seus setores e assentos. **403** / **404**.
- **422** (`message`): a venda já abriu.

## 5. EventResource

| Campo | Observação |
|---|---|
| `id`, `name`, `description`, `venue` | |
| `starts_at`, `sales_open_at` | ISO 8601 em UTC |
| `sales_status` | `upcoming`, `open` ou `closed` (calculado na hora) |
| `organizer_id` | só para admin e para o dono. O cliente não vê |
| `created_at` | |

## 6. Trava na remoção de organizador

`DestroyOrganizerService` passa a recusar a remoção quando o organizador tem evento com `starts_at` no futuro, lançando uma exceção de domínio (`BusinessRuleException`) que a API responde como **422** com `message`. A spec `organizadores` já previa essa trava.

## 7. Modelo de dados

Tabela `events`:

| Coluna | Tipo | Observação |
|---|---|---|
| `id` | bigint, PK | |
| `organizer_id` | FK `users` | índice composto com `starts_at` |
| `name` | varchar(255) | |
| `description` | text, nullable | |
| `venue` | varchar(255) | |
| `starts_at` | datetime (UTC) | índice |
| `sales_open_at` | datetime (UTC) | a regra "abre antes do início" **não** é uma constraint: vive no service |
| `created_at`, `updated_at` | | |

Índices: `(organizer_id, starts_at)` (listagem do organizador) e `(starts_at)` (catálogo). A busca por nome e local usa `LIKE` por ora. Se o volume pedir, vira índice FULLTEXT na Fase 5.

## 8. Casos de teste esperados (Pest, MySQL)

- **Escopo da listagem:** admin vê todos; organizador só os próprios; cliente vê os eventos de todos os organizadores, inclusive os que já começaram, sem filtro de data por padrão; organizador não vê evento de outro organizador.
- **Filtros e paginação:** `search` por nome e por local (com escape de curingas), `starts_from` e `starts_to`, `organizer_id` só para admin, `sort` e `direction`, 15 por padrão, `per_page` até 100.
- **Cadastro:** organizador cria para si e ignora `organizer_id` enviado; admin exige `organizer_id` e ele deve ser um organizador; cliente recebe 403; 403 antes de 422; 422 para datas inválidas (`starts_at` no passado, `sales_open_at` depois de `starts_at`) e campos ausentes; um `reservation_ttl_minutes` enviado é ignorado (o prazo é global).
- **Ver:** cliente vê qualquer evento; organizador só o próprio (403 no de outro); `organizer_id` aparece só para admin e dono; `sales_status` correto nos três estados.
- **Editar:** dono e admin editam; outro organizador e cliente recebem 403; ao menos um campo; `starts_at` e `sales_open_at` continuam consistentes; **depois que a venda abre**, mudar `starts_at` ou `sales_open_at` dá 422 e mudar nome, descrição e local continua permitido.
- **Remover:** dono e admin removem antes da venda e os setores e assentos somem junto; depois da venda aberta dá 422; outro organizador e cliente recebem 403.
- **Organizador:** remoção bloqueada com evento em aberto (`starts_at` no futuro, 422) e liberada quando só há eventos que já aconteceram.
- **Permissions e seeder:** idempotente, `customer` com `events.view-any` e `organizer` com `events.manage-own`.
- **Documentação:** as rotas aparecem em `/docs/api` com o cadeado do Bearer.

## 9. Decisões confirmadas

Todos os pontos abaixo foram aprovados (o catálogo sem filtro de data por padrão já reflete a revisão):

1. **Catálogo do cliente sem filtro de data por padrão**; todos os filtros de listagem são opcionais.
2. **Evento travado depois da abertura da venda:** só nome, descrição e local mudam, e a remoção só é permitida antes dela.
3. **Prazo da reserva global** (`config/reservations.php` + `RESERVATION_TTL_MINUTES`, padrão 10 minutos), e não por evento. Revisão aprovada em dezembro de 2026; a coluna `reservation_ttl_minutes` saiu da tabela `events`.
4. **Admin informa `organizer_id` ao criar**, e organizador cria sempre para si.
5. **Organizador sem acesso ao evento de outro responde 403** (e não 404).
6. **`sales_status` calculado** na resposta (`upcoming`, `open`, `closed`).
7. **Trava na remoção de organizador** só com evento em aberto (`starts_at` no futuro), implementada junto com esta spec (422); eventos que já aconteceram não bloqueiam.
