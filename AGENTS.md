<laravel-boost-guidelines>
=== .ai/api rules ===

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

=== .ai/arquitetura rules ===

# Arquitetura da API

## Camadas

Controller -> FormRequest -> Service -> Resource. Não existe camada de Actions nem de Repository.

- **Controller**: um por escopo, com todos os métodos (`index`, `store`, `show`, `update`, `destroy`). Ex.: `EventController`, `CustomerController`, `OrganizerController`. Só autoriza, chama o service e monta a resposta.
- **FormRequest**: validação de entrada, um por operação (`IndexEventRequest`, `StoreEventRequest`, `UpdateEventRequest`).
- **Service**: responsabilidade única, **um por operação** em cada contexto: `IndexXService`, `StoreXService`, `UpdateXService`, `DestroyXService`. Cada um tem um único método público `execute()`. Recebe o array já validado (sem DTO), executa a regra de negócio e abre a própria transação quando grava. Não conhece `Request` nem `Response`.
- **Resource**: toda resposta passa por API Resource. Nunca devolva o model direto.
- O `show` não tem service: usa route model binding, autorização por Policy e Resource.

## Estrutura de pastas

```
app/Enums/                        enums (RoleName: admin, organizer, customer)
app/Http/Controllers/Api/V1/
app/Http/Requests/Api/V1/<Contexto>/
app/Http/Resources/Api/V1/
app/Services/<Contexto>/
app/Policies/
app/Concerns/                     traits compartilhadas
app/Exceptions/                   exceções de domínio
routes/api.php                    prefixo v1
tests/Feature/Api/V1/<Contexto>/  um arquivo por operação
```

## Autenticação e autorização

- Autenticação: Laravel Sanctum (token pessoal). Rotas protegidas usam `auth:sanctum`.
- Perfis e permissões: Spatie laravel-permission (roles e permissions associadas ao usuário). Roles: `admin`, `organizer`, `customer` (enum `App\Enums\RoleName`).
- `admin` é o perfil master, com todas as permissões do sistema. **Ele é identificado só pela role:** o `Gate::before` libera qualquer verificação e o admin **nunca recebe permissions** (nem direta, nem pela role). Por isso:
  - permission só existe quando uma role não-admin a possui (ex.: `events.view-any` do cliente, `events.manage-own` do organizador); o que é exclusivo do admin não ganha linha em `permissions`;
  - autorize **sempre pelo Gate** (`can()`, `Gate::allows/authorize` e o middleware `can:`). **Nunca** use `hasPermissionTo()` nem os middlewares `permission:` e `role_or_permission:` do Spatie: eles não passam pelo Gate e devolvem `false` para o admin.
- **Onde autorizar:** no `authorize()` do FormRequest quando a rota tem FormRequest (assim a autorização vem **antes** da validação: 403 antes de 422), e com `Gate::authorize(...)` no controller nas rotas sem FormRequest (ex.: `show`).
- **Policies por contexto, mesmo model:** organizadores e clientes são o mesmo model (`User`), então uma Policy por model não serve. Cada Policy (`OrganizerPolicy`, `CustomerPolicy`) é ligada a **Gates nomeados** `<contexto>.<ação>` (ex.: `organizers.view`), os mesmos nomes das permissions. Eles são registrados no `AppServiceProvider`. Use sempre `Gate::allows/authorize('organizers.update', $organizer)`.
- **Route binding por role:** `{organizer}` e `{customer}` só resolvem `User` com a role certa e não removido; qualquer outro id responde 404.
- **Atualização é PATCH** (parcial). Registre a rota `update` explicitamente com `Route::patch` e exclua `update` do `apiResource`, para não expor também o PUT.
- **Remoção de pessoa = anonimização + soft delete** (`AnonymizeUserService`). Nunca apague o registro de fato.
- Autorização por Policies (e Gates quando a regra não é de um model). As Policies consultam permissions/roles do Spatie e também a posse do recurso: organizador só acessa os próprios eventos, cliente só as próprias compras.
- Quem pode cadastrar o quê: **cliente se autocadastra (rota pública)**. **Organizador só é cadastrado por admin.**

## Convenções

- **Traits de FormRequest** (em `app/Concerns`): `NormalizesEmail` (e-mail em minúsculas), `RequiresAtLeastOneField` (PATCH exige ao menos um campo, usado dentro de `after()`) e `ActsOnOwnRecord` (`isOwnRecord('organizer')`, para exigir a senha atual só quando o usuário edita o próprio cadastro). Reaproveite-as. As **regras de validação ficam inline** em `rules()` de propósito: o Scramble lê o `rules()` literalmente para gerar a documentação.
- **Análise estática:** `make stan` (Larastan, nível 6) deve ficar limpo. Scopes de Eloquent recebem `@param Builder<Model> $query`, e atributos com cast de data são declarados em `@property` na classe do model.

- **Regra de negócio fica no service, não no banco.** Relações entre campos (ex.: a venda abre antes do início do evento) são validadas em um service (`ValidateEventDatesService`) e respondem 422. O banco garante só integridade estrutural: chaves estrangeiras, `unique` e `NOT NULL`. Não crie `CHECK` para regra de negócio.
- **Concorrência e locks (InnoDB, REPEATABLE READ):** trave linhas **pela chave primária**, sempre em **ordem crescente de id**. Para remover ou atualizar, ache os ids com uma leitura comum e apague/atualize **pela chave primária**: um `DELETE`/`UPDATE`/`SELECT ... FOR UPDATE` filtrando por coluna indexada (sobretudo por chave que pode não existir) trava intervalos (gap locks) e pode formar deadlock ou bloquear reservas novas. Quando a condição pode mudar entre a busca e a escrita, reavalie-a na própria escrita (`whereIn('reservation_id', subconsulta)`). Antes de "otimizar" uma dessas consultas, leia os comentários do `StoreReservationService`.
- **Esperas de lock curtas:** `DB_LOCK_WAIT_TIMEOUT` (padrão 1 s) é definida na conexão (`config/database.php`). Transações disputadas usam `DB::transaction($fn, attempts: 3)` e traduzem deadlock e espera esgotada em 409.
- **Exceções de resposta:** `BusinessRuleException` (422, `message`), `ConflictException` (409, `message`) e `SeatUnavailableException` (409, `message` e `seat_ids`).
- **Notificações:** o envio é job (`app/Jobs`), o estado do provedor é um circuit breaker no Redis e toda mudança passa por `app/Services/Notification`. Não chame o provedor dentro da transação da compra.
- **Rotinas agendadas** ficam em `app/Console/Commands` (finas) chamando um service; a agenda está em `routes/console.php`. Devem ser **idempotentes** e não podem ser parte da correção do que o cliente vê (a disponibilidade é decidida pela data).
- Models usam `$fillable`/atributos do Laravel e relacionamentos tipados. Evite lógica de negócio em models.
- Regras de domínio que falham lançam exceções em `app/Exceptions`, tratadas para resposta HTTP adequada.
- Código formatado com Pint (`make pint`).

=== .ai/dominio rules ===

# Regras de domínio

## Atores

- **Admin**: master, todas as permissões. Cadastra organizadores e administra o sistema.
- **Organizador**: usuário do sistema sem dado próprio além do cadastro. Cadastra eventos e mapa de assentos (setor, fileira, número) e vê dados e relatórios só dos **próprios** eventos.
- **Cliente (comprador)**: se autocadastra (cadastro público). Lista assentos disponíveis, reserva um ou mais, confirma a compra, cancela e vê só as **próprias** compras.
- **Provedor de notificação**: segundo serviço, instável de propósito (lento, com erro e com entrega duplicada), em `provider/`.

## Regras de negócio

1. A reserva de assento é **temporária**. Se a compra não for confirmada no prazo definido (ex.: 10 min), o assento volta a ficar disponível.
2. Um assento **nunca** pode ser reservado ou vendido para duas pessoas ao mesmo tempo, nem com várias instâncias da aplicação. A garantia vale no banco, não só em memória.
3. Ao confirmar a compra (após o pagamento), gera-se o **ingresso** (código/QR) e notifica-se o comprador por **HTTP** no provedor. O envio é assíncrono (fila) e tolerante a falha.
4. O comprador **nunca** pode ficar com dois ingressos para a mesma compra, e **nunca** pode ficar sem notificação de forma silenciosa. Falhas precisam ficar visíveis (estado, log ou fila de falhas).
5. Se o provedor ficar fora do ar por muito tempo, novas compras **não travam** e a API não fica chamando o provedor indefinidamente.
6. Uma compra confirmada pode ser **cancelada**, liberando o assento para venda.
7. Organizador só vê dados e relatórios dos próprios eventos. Cliente só vê as próprias compras.

## CPF e LGPD

- O CPF fica em `users` (coluna própria), **opcional no cadastro** do cliente.
- A **compra exige CPF**: se o usuário não tem, a API devolve erro pedindo que ele atualize o cadastro. Ao emitir o ingresso, o CPF do usuário é **copiado** para o ingresso (conferência na entrada).
- Proteção: armazenar **criptografado** e manter um **hash** (para busca e unicidade sem expor o valor). Nunca devolver o CPF completo em respostas (use máscara), nunca registrá-lo em logs e nunca enviá-lo no payload ao provedor de notificação.
- Colete só o mínimo necessário (minimização) e preveja anonimização do CPF.

## Evento, setores e assentos

- Evento: nome, descrição, local, `starts_at` (início), e `sales_open_at` (abertura da venda). Datas em UTC. O **prazo da reserva é global**, não do evento: `config('reservations.ttl_minutes')`, via `RESERVATION_TTL_MINUTES` no `.env` (padrão 10 minutos). Pertence a um organizador.
- O catálogo é visível a todo cliente logado (todos os eventos, **sem filtro de data por padrão**; filtros de listagem são opcionais). O organizador só gerencia os próprios eventos.
- `sales_status`: `upcoming` (a venda ainda não abriu), `open` ou `closed` (o evento já começou). **Depois que a venda abre, o evento e o mapa travam**: só nome, descrição e local mudam, e o evento, os setores e os assentos não podem ser criados nem removidos (422).
- O mapa é gerado em lote por setor (fileiras A, B, ..., Z, AA..., assentos de 1 a N, até 100 x 100). O preço é **por setor**, em **centavos** (inteiro).
- A tabela `seats` **não tem coluna de estado**: a situação do assento (`available`, `reserved`, `sold`) vem das reservas, com uma única definição em `Seat::statusExpression()` (scope `withStatus()`). Veja a seção "Reserva, compra e ingresso".
- Um organizador não pode ser removido enquanto tiver evento em aberto (`starts_at` no futuro).
- Os ingressos e a cópia do CPF só são mantidos **até a data do evento** (rotina diária os apaga; a reserva confirmada fica). A rota para "usar o ingresso" na entrada não é requisito e fica por último.

## Reserva, compra e ingresso (spec `reserva-e-checkout`)

- **Reserva** (`POST /events/{event}/reservations`): cliente ou admin, com **CPF** (sem CPF, 422 pedindo o cadastro), venda aberta (`sales_open_at` <= agora < `starts_at`), um ou mais assentos, **tudo ou nada**, **sem limite de assentos** por reserva (regra de produto não definida; sugestão para o ADR). Dura `reservations.ttl_minutes`; cada reserva grava o próprio `expires_at`.
- **Estado deduzido das datas**, sem coluna `status`: `confirmed` (`confirmed_at`), `cancelled` (`cancelled_at`), `expired` (sem confirmação e `expires_at` no passado), `pending`. Não existe coluna "expirada".
- **Disponibilidade decidida pela data, na hora da consulta**: reserva vencida libera o assento no instante em que `expires_at` passa, mesmo antes de qualquer limpeza. **Nenhuma rotina participa da correção.** Toda consulta de disponibilidade usa `Seat::withStatus()`/`statusExpression()`; nunca escreva outra versão.
- **Um item por assento** (`reservation_items`, `UNIQUE(seat_id)`). Reserva abandonada/vencida perde os itens e **mantém o cabeçalho** (`reservations`), usado para contagem e relatórios.
- **Confirmação** é o webhook de pagamento simulado (`POST /webhooks/reservations/{reservation}/confirm`): token `PAYMENT_WEBHOOK_TOKEN` no cabeçalho `Authorization: Bearer` (ou o login de um admin). **Idempotente**; 409 se a reserva venceu ou foi cancelada. Gera **um ingresso por assento** na mesma transação. Em produção o webhook seria assinado (HMAC).
- **Ingresso**: código aleatório de 128 bits (é tudo o que o **QR em SVG** contém, sem dado pessoal), preço copiado e **cópia própria do CPF** (criptografada + `cpf_hash`), que o mantém válido mesmo se o cliente for removido. `UNIQUE(reservation_id, seat_id)` impede ingresso duplicado. O CPF só aparece mascarado.
- **Cancelamento** (`POST /reservations/{reservation}/cancel`): só compra confirmada, reserva inteira; apaga ingressos e itens (os assentos voltam na hora) e grava `cancelled_at`. O cliente cancela até `starts_at` menos `reservations.cancellation_deadline_days` dias (múltiplos de 24 h; padrão 0); o admin, a qualquer momento.
- **Remoção de cliente**: encerra só as reservas **pendentes** (apaga os itens e vence o prazo). **Compra confirmada nunca é tocada**: o assento continua vendido e o ingresso continua válido.
- **Indicadores** (reservas, confirmadas, canceladas, expiradas) do evento e do cliente: `GET /events/{event}/stats` (dono e admin) e `GET /customers/{customer}/stats` (o próprio e admin). **Só a rotina `reservations:reconcile` os escreve**, recalculando pelas datas, então têm atraso de até o intervalo dela (`reservations.reconcile_every_minutes`, padrão 5 min). Reservar, confirmar e cancelar não mexem neles.
- **Rotinas agendadas**: `reservations:reconcile` (apaga itens vencidos e recalcula indicadores; uma execução por vez) e `tickets:purge-past-events` (diária, 03:00).

### Como o mesmo assento nunca é vendido duas vezes

Três camadas em `StoreReservationService`: (1) lock `FOR UPDATE` das linhas de `seats` pedidas, **em ordem de id**; (2) com o lock, remove o item vencido e confere o que sobrou com **leitura comum** (a leitura travante por chave inexistente trava o gap do índice único e causa deadlock; medido); (3) `UNIQUE(seat_id)` como rede final. Deadlock, espera de lock esgotada (`DB_LOCK_WAIT_TIMEOUT`, padrão 1 s) e violação do `UNIQUE` respondem **409**, nunca 500. A confirmação trava a linha da reserva e confere o prazo **depois** do lock; quem libera um item vencido reavalia a condição no próprio `DELETE`, então nunca apaga o assento de uma compra confirmada.

## Notificação ao comprador (spec `notificacoes`)

- **Outbox:** a confirmação grava a linha de `notifications` na **mesma transação** que emite os ingressos (`UNIQUE(reservation_id, type)`: no máximo uma por compra). Depois do commit, `NotificationDispatcher` despacha o job `SendNotificationJob` (fila `notifications`). **Um e-mail por reserva**, com todos os ingressos. Só confirmação notifica; cancelamento não.
- **A compra nunca depende do provedor.** O envio é job separado; os erros do provedor não viram exceção do job, são gravados na tabela (`status`, `attempts`, `next_attempt_at`, `last_error`, `last_error_at`).
- **Estados:** `pending`, `sent` (só com 2xx), `failed` e `skipped`. O job reivindica a linha com `UPDATE` atômico por chave primária (`locked_until`): só um envio por vez por notificação.
- **Retry:** tempo limite de 3 s; tempo limite, conexão, 5xx e 429 repetem com espera crescente (`NOTIFICATION_BACKOFF_SECONDS`), até `NOTIFICATION_MAX_ATTEMPTS`; outro 4xx vira `failed` na hora. Reenvio manual: `notifications:retry-failed`.
- **Circuit breaker** (`NotificationCircuitBreaker`, estado no Redis): abre na hora com 503 + `Retry-After`, ou com 5 falhas seguidas. Aberto, ninguém chama o provedor e as notificações esperam **sem gastar tentativa** (`last_error` com o prefixo `Notification::CIRCUIT_OPEN`); uma única chamada de sondagem por vez decide se fecha. Uma queda longa nunca joga notificação em `failed`.
- **At-least-once:** pode duplicar o e-mail (o provedor duplica e o tempo limite pode ocorrer depois do envio), mas toda cópia traz os **mesmos códigos de ingresso**. `Idempotency-Key` = uuid da notificação.
- **Varredura** (`notifications:dispatch-pending`, a cada minuto) redespacha pendentes sem job.
- **Observabilidade:** Grafana provisionado como código em `.docker/grafana` (dashboard `Notificações` e 3 alertas), lendo o MySQL com o usuário **somente leitura** `grafana_ro` (só `notifications` e `reservations`). Não há painel administrativo na API: o projeto não tem front.

## Relatório de vendas (spec `relatorio-de-vendas`)

- `GET /events/{event}/sales-report` (dono e admin, Gate `viewSalesReport`). Venda = reserva **confirmada e não cancelada**, no dia da confirmação (UTC); a compra cancelada aparece à parte, no dia do cancelamento. Fonte: reservas e itens, **não** os ingressos (a retenção os apaga depois do evento).
- O relatório **lê o resumo** `event_sales_daily` e `event_sector_sales_daily`, que **só a conciliação escreve** (`RecountEventSalesService`, só nos dias alterados, apaga e regrava na mesma transação). Atraso de até o intervalo da conciliação (`calculated_at`). Não agregue reservas e itens na requisição: com 200 mil ingressos levava 5 a 7 s.
- `sales:rebuild [--event=ID]` reconstrói a história inteira (dados anteriores ao relatório ou reparo). `make seed-sales` cria o evento de ~200 mil ingressos (fora do `DatabaseSeeder`).

=== .ai/projeto rules ===

# Projeto: API de venda de ingressos com assentos numerados

Teste técnico Back-end Sênior (PHP). API Laravel para venda relâmpago (flash sale) de ingressos com assentos numerados, em fases. O foco avaliado é raciocínio de engenharia sob concorrência e falha: nunca vender o mesmo assento duas vezes, notificação confiável e idempotente, resiliência quando o provedor cai e conformidade com a LGPD.

## Como trabalhar neste projeto

- Responda e documente em português do Brasil, com acentuação correta. Identificadores de código ficam em inglês.
- Este é um trabalho em pair programming. As **decisões arquiteturais são do usuário**: pergunte antes de propor, e só execute depois de aprovação explícita.
- Não adicione dependências, pastas base nem arquivos de documentação sem aprovação.
- O usuário precisa explicar cada escolha em entrevista técnica. Prefira código simples e fácil de alterar ao vivo a abstrações.

## Tudo roda em containers

Nada de PHP, Composer ou Node no host. Use os comandos do `Makefile` (veja `make help`) ou `docker compose exec`:

- `make up` / `make down` / `make ps` / `make logs s=<servico>`
- `make artisan c="migrate:status"`, `make composer c="require pacote/nome"`, `make tinker`
- `make test` (Pest em MySQL real, banco `atlas_testing`), `make pint` e `make stan` (Larastan)
- `make mysql`, `make redis-cli`

O pool do PHP-FPM da API fica em `.docker/app/php-fpm.conf` (30 processos, no lugar dos 5 do padrão da imagem, por causa do teste de carga). Portas e nome do projeto ficam em `.docker/.env`, não no `.env` do Laravel. Os arquivos de Docker ficam em `.docker/`, e o `docker-compose.yml` fica na raiz.

## Serviços da stack

`nginx` (API), `app` (PHP-FPM 8.5), `worker` (fila Redis), `scheduler`, `init` (instala dependências, migra e popula), `mysql` 8.4, `redis` 7 e `provider`.

`provider/` é um **segundo projeto Laravel**, o provedor de notificação simulado. É um projeto seco: sem Boost e sem configuração de IA própria (valem as da raiz). Só responde na rede interna, em `http://provider:8080` (`NOTIFICATION_PROVIDER_URL`). Seu modo "fora do ar" é o maintenance mode do Laravel (`make provider-down` e `make provider-up`, resposta 503 com `Retry-After`), e a rota `/up` continua 200 em manutenção. Comandos nele usam `make provider-artisan c="..."`.

`mailpit` recebe o SMTP do provedor (interface em `http://localhost:8025`). `grafana` (`http://localhost:3001`, `make grafana`) mostra o dashboard e os alertas das notificações; o usuário somente leitura do MySQL é recriado a cada `make up` pelo serviço `grafana-db`. Entregáveis do enunciado: `README.md`, `DECISIONS.md` e o ADR em `docs/adr/` (fonte `.md` e `.pdf`). Esses arquivos são do usuário: não os reescreva sem pedido.

=== .ai/testes rules ===

# Testes

- Framework: **Pest**. Rodar com `make test` (filtro opcional: `make test f=NomeDoTeste`).
- Os testes rodam em **MySQL real**, no banco `atlas_testing` (criado automaticamente), configurado no `phpunit.xml`. Não use SQLite em memória: ele não reproduz locks e concorrência, que são o ponto central do teste técnico.
- Estrutura: `tests/Feature/Api/V1/<Contexto>/` com um arquivo por operação (`StoreEventTest`, `IndexEventTest`...). Cubra sucesso, validação (422), não autenticado (401), sem permissão (403) e acesso ao recurso de outro dono.
- Cobertura obrigatória nas fases 1 a 3: fluxos de cadastro e listagem, reserva sem duplicidade, expiração da reserva, confirmação com geração única de ingresso, notificação com retry e idempotência, cancelamento.
- **Concorrência:** os testes de feature rodam dentro de uma transação, então não reproduzem processos paralelos. Eles simulam as corridas com `DB::beforeExecuting(...)` (um intruso grava entre duas consultas) e simulam deadlock e espera de lock esgotada lançando a mensagem do MySQL. A disputa em paralelo de verdade é verificada no teste de carga.
- **Mutações:** depois de uma regra de concorrência ou de dinheiro, quebre-a de propósito (script Python com `assert old in arquivo` e `try/finally` para restaurar; o `sed` do macOS não serve) e confirme que algum teste falha. Um mutante que passa revela um teste que não testa. Já aconteceu com a janela de vencimento (coberta sem querer pela folga da marca d'água) e com compras confirmadas de prazo vencido.
- Para o tempo, use `$this->travelTo()`/`travel()`. Ao testar a conciliação, lembre da folga de 1 minuto da marca d'água.
- Cuidado com os cabeçalhos do teste: `actingWithToken()` deixa o `Authorization` nas chamadas seguintes do mesmo teste. Para testar "anônimo" depois de um usuário, chame `flushHeaders()` ou faça a chamada anônima primeiro.
- Chamadas HTTP ao provedor são simuladas nos testes unitários e de feature (`Http::fake`). A integração real é validada pelo ambiente Docker.
- O teste de carga (50+ requisições concorrentes disputando 10 assentos) é um script à parte, com evidência no README.
- **Teste de carga:** `make artisan c="load:reserve-seats"` (opções `--buyers`, `--seats`, `--seats-per-order`, `--keep`) dispara as reservas em paralelo pela rede interna e confere o banco contra as respostas. Os testes do comando estão em `tests/Feature/Console/LoadReserveSeatsTest.php`. Ao mexer na reserva, rode o comando antes de dar por concluído.
- Os testes de feature têm `Queue::fake()` e `Http::preventStrayRequests()` globais (`tests/Pest.php`): quem chama o provedor precisa de `Http::fake()` (use `Http::sequence()` para respostas diferentes; chamadas repetidas ao mesmo stub devolvem a primeira).

=== foundation rules ===

# Laravel Boost Guidelines

## Foundational Context

This application is a Laravel application running on PHP 8.5. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.
- JS packages: check `package.json` for the installed versions.

## Skills Activation

This project has domain-specific skills available in `**/skills/**`. You MUST activate the relevant skill whenever you work in that domain—don't wait until you're stuck.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If a frontend change doesn't show in the UI or you get a "Unable to locate file in Vite manifest" error, run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server with tools designed specifically for this application. Prefer Boost tools over manual alternatives like shell commands or file reads.
- Use `database-query` to run read-only queries against the database instead of writing raw SQL in tinker.
- Use `database-schema` to inspect table structure before writing migrations or models.
- Use `get-absolute-url` to resolve the correct scheme, domain, and port for project URLs. Always use this before sharing a URL with the user.
- Use `browser-logs` to read browser logs, errors, and exceptions. Only recent logs are useful, ignore old entries.

## Searching Documentation (IMPORTANT)

- Use `search-docs` before changes that depend on Laravel ecosystem APIs, behavior, configuration, or version-specific syntax. Skip it for copy-only edits and other changes where package documentation is irrelevant. Reuse sufficient results already in context instead of searching again.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

## Project Rules

- This project contains committed, area-grouped rules in `.ai/rules` when that directory exists, including path-scoped framework guidelines under `.ai/rules/boost`. Before you enter plan mode or create/edit any file, you MUST first: open @.ai/rules/index.md (it maps file globs to rule files), read every rule file whose globs cover the path(s) in scope, and run `grep -rin 'keyword' .ai/rules` to catch what a path match alone misses. Do not write code until you have read and are following every matching rule. If `.ai/rules` does not exist, continue without it.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Use TitleCase for Enum keys: `FavoritePerson`, `BestLake`, `Monthly`.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== tests rules ===

# Test Enforcement

- Add or update tests for behavior and logic changes when a test provides meaningful regression coverage.
- Pure copy, styling, and layout-only changes do not require new or updated tests.
- When test coverage applies, run the affected tests and ensure they pass.
- Test the changed behavior and its important failure modes, but do not add tests beyond them.
- Read the `testing-best-practices` skill before writing tests.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== pest/core rules ===

# Pest

- This project uses Pest. Create tests with `php artisan make:test --pest {name}`.
- Do not include the test suite directory in `{name}`. Use `SomeFeatureTest`, not `Feature/SomeFeatureTest`.
- Read the `testing-best-practices` skill for guidance on coverage, naming, structure, dependency isolation, and review.
- Do not delete tests or test files without approval. They are part of the application.

## Running Tests

- Run the narrowest set of tests that covers the change. Pass a file path or `--filter=testName` to `php artisan test --compact`.
- Rerun a test after each change to it.
- Run `vendor/bin/pest` to call the test runner directly. It accepts the same file path and `--filter=testName` arguments.

</laravel-boost-guidelines>
