# Spec: Setores e assentos

Status: **aprovada**

## 1. Objetivo

Permitir que o organizador monte o **mapa de assentos** de um evento (setor, fileira, número) por **geração em lote**, e que o cliente liste os assentos do evento para escolher onde sentar. O preço é definido **por setor**.

O evento está na spec `eventos`. Reservar e comprar um assento está em `reserva-e-checkout`.

## 2. Regras de negócio

1. Um evento tem **setores** e cada setor tem **assentos**. O assento é identificado por setor, fileira e número.
2. O organizador cria um setor informando `name`, `price_cents`, `rows` (quantidade de fileiras) e `seats_per_row` (assentos por fileira). O sistema **gera os assentos**: fileiras `A`, `B`, ..., `Z`, `AA`, `AB`, ... e números de `1` a `seats_per_row` em cada uma.
3. O nome do setor é **único dentro do evento**.
4. O preço fica no **setor** e vale para todos os assentos dele. É um inteiro em **centavos de real** (BRL), e `0` é aceito (setor gratuito).
5. **Limites:** `rows` de 1 a 100 e `seats_per_row` de 1 a 100, então no máximo **10.000 assentos por setor**. `price_cents` até 10.000.000 (R$ 100.000,00).
6. **O mapa só muda antes da abertura da venda** (`sales_open_at`). Depois disso não se criam, editam nem removem setores. Isso evita mexer em preço e disponibilidade no meio da disputa por assentos.
7. A geometria de um setor (`rows`, `seats_per_row`) **não é editável**. Para mudá-la, remove-se o setor (antes da venda) e cria-se outro.
8. Editar um setor altera só `name` e `price_cents`.
9. Remover um setor remove também os seus assentos.
10. **Quem pode o quê** segue o evento: quem pode **ver** o evento vê os setores e assentos dele; só o **dono do evento** ou o admin gerencia o mapa. Cliente só lê.
11. A listagem de assentos é paginada (15 por padrão, `per_page` até 100).
12. Erros de regra de negócio (mapa fechado) respondem **422** com `message`.

## 3. Permissões

Não há permissions novas. O mapa herda do evento (`EventPolicy`):

| Ação | Admin | Dono do evento | Outro organizador | Cliente |
|---|---|---|---|---|
| Listar e ver setores e assentos | sim | sim | não (403) | sim |
| Criar, editar e remover setor | sim | sim, antes da venda | não (403) | não (403) |

Ver exige `view` no evento, e gerenciar exige `update` no evento. Os setores são resolvidos de forma **aninhada**: um setor de outro evento responde 404.

## 4. Endpoints

Prefixo `/api/v1`, todos com `auth:sanctum`. Controllers: `SectorController` (`index`, `store`, `show`, `update`, `destroy`) e `SeatController` (`index`).

### `GET /events/{event}/sectors`

Query: `sort` (`name`, `price_cents`, `created_at`; padrão `name`), `direction`, `page` e `per_page`.

- **200**: lista paginada de `SectorResource`. **403** / **404**.

### `POST /events/{event}/sectors` (admin ou dono)

| Campo | Regra |
|---|---|
| `name` | obrigatório, texto, máx. 100, único no evento |
| `price_cents` | obrigatório, inteiro de 0 a 10.000.000 |
| `rows` | obrigatório, inteiro de 1 a 100 |
| `seats_per_row` | obrigatório, inteiro de 1 a 100 |

- **201**: `SectorResource`, com os assentos já gerados. **403** / **404** / **422**.
- **422** (`message`): a venda do evento já abriu.

### `GET /events/{event}/sectors/{sector}`

- **200**: `SectorResource`. **403** / **404** (setor de outro evento).

### `PATCH /events/{event}/sectors/{sector}` (admin ou dono)

Aceita `name` (único no evento) e `price_cents`. Ao menos um campo. `rows` e `seats_per_row` são ignorados.

- **200**: `SectorResource`. **403** / **404** / **422**; **422** (`message`) se a venda já abriu.

### `DELETE /events/{event}/sectors/{sector}` (admin ou dono)

- **204**: setor e assentos removidos. **403** / **404**.
- **422** (`message`): a venda já abriu.

### `GET /events/{event}/seats`

Lista os assentos do evento, ordenados por setor, fileira e número.

Query: `sector_id`, `row` (ex.: `A`), `page` e `per_page` (1 a 100; padrão 15).

- **200**: lista paginada de `SeatResource`. **403** / **404** / **422**.

## 5. Resources

**`SectorResource`:** `id`, `event_id`, `name`, `price_cents`, `rows`, `seats_per_row`, `seats_count`, `created_at`.

**`SeatResource`:** `id`, `sector_id`, `sector_name`, `row`, `number`, `label` (ex.: `A-12`), `price_cents` (do setor) e `status`.

O `status` do assento só terá significado real com a spec `reserva-e-checkout`. **Até lá a API devolve `available` para todos os assentos.** Quando houver reservas e ingressos ele passa a ser `available`, `reserved` ou `sold`, e a listagem ganha o filtro por `status`.

## 6. Modelo de dados

Tabela `sectors`:

| Coluna | Tipo | Observação |
|---|---|---|
| `id` | bigint, PK | |
| `event_id` | FK `events`, cascade | |
| `name` | varchar(100) | **único** com `event_id` |
| `price_cents` | int unsigned | |
| `rows_count` | smallint unsigned | |
| `seats_per_row` | smallint unsigned | |
| `created_at`, `updated_at` | | |

Tabela `seats`:

| Coluna | Tipo | Observação |
|---|---|---|
| `id` | bigint, PK | |
| `event_id` | FK `events`, cascade | desnormalizado, para listar e travar assentos por evento sem junção |
| `sector_id` | FK `sectors`, cascade | |
| `row_label` | varchar(4) | `A`, `B`, ..., `AA`... |
| `number` | smallint unsigned | |

Índices: **único** `(sector_id, row_label, number)`, e `(event_id, sector_id, row_label, number)` para a listagem ordenada.

A geração insere os assentos em **lotes** (por exemplo 1.000 por vez) dentro de **uma transação**: ou o setor nasce completo, ou não nasce. O nome único do setor também é garantido no banco, e uma criação concorrente com o mesmo nome responde 422, não 500.

**A tabela `seats` ainda não tem coluna de estado.** Como o mesmo assento nunca pode ser reservado por duas pessoas é a decisão de concorrência da spec `reserva-e-checkout` (e do ADR), esta spec não a antecipa. Se aquela escolha exigir uma coluna em `seats`, será uma migration nova.

## 7. Casos de teste esperados (Pest, MySQL)

- **Geração:** setor com 3 fileiras e 4 assentos cria 12 assentos (`A-1` a `C-4`); mais de 26 fileiras gera `AA`, `AB`...; rótulos únicos; tudo em uma transação (falha no meio não deixa setor pela metade).
- **Validação:** 422 para nome duplicado no evento, `rows` e `seats_per_row` fora de 1 a 100, preço negativo, acima do teto, fracionário ou ausente; preço `0` é aceito.
- **Mapa fechado:** depois de `sales_open_at`, criar, editar e remover setor dá 422.
- **Edição:** só `name` e `price_cents` mudam; `rows` e `seats_per_row` enviados são ignorados; nome continua único (ignorando o próprio).
- **Remoção:** setor e assentos somem juntos; remover o evento remove setores e assentos.
- **Autorização:** dono e admin gerenciam; outro organizador e cliente recebem 403; 403 antes de 422; cliente e organizador veem os setores de quem pode ver o evento.
- **Aninhamento:** setor de outro evento responde 404.
- **Listagem de assentos:** paginação (15 padrão, teto de 100), filtros `sector_id` e `row`, ordem por setor, fileira e número, todos `available`, `label` e `price_cents` corretos.
- **Documentação:** as rotas aparecem em `/docs/api`.

## 8. Decisões confirmadas

Todos os pontos abaixo foram aprovados **como sugeridos**:

1. **Mapa fechado depois da abertura da venda** (não se cria, edita nem remove setor).
2. **Limites:** `rows` e `seats_per_row` de 1 a 100 (até 10.000 assentos por setor); nome do setor único por evento.
3. **Preço em centavos** (inteiro de 0 a 10.000.000, em BRL), com `0` permitido.
4. **Geometria imutável:** para mudar fileiras ou assentos, remove-se o setor e cria-se outro.
5. **`status` do assento provisório:** devolve `available` até a spec de reserva, e o filtro por status chega com ela.
6. **Sem coluna de estado em `seats` por enquanto**, deixando o mecanismo de concorrência para a spec `reserva-e-checkout`, onde você decide.
