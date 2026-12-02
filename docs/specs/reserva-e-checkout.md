# Spec: Reserva e checkout

Status: **aprovada e implementada** (a notificação ao comprador fica para a spec seguinte)

## 1. Objetivo

Permitir que o cliente **reserve** um ou mais assentos de um evento por tempo limitado, que a reserva seja **confirmada** (pagamento simulado, recebido como um webhook), que cada assento confirmado gere um **ingresso** com **QR code**, e que uma compra confirmada possa ser **cancelada**, liberando os assentos.

A spec também define os **indicadores** (reservas, confirmadas, canceladas e expiradas) do evento e do cliente, que alimentam os relatórios.

Fora desta spec: **notificação ao comprador** (provedor instável, fila, retry), teste de carga, relatórios de vendas, README, DECISIONS.md e ADR.

Mapa de assentos e eventos: specs `eventos` e `setores-e-assentos`.

## 2. Regras de negócio

### Reserva

1. Reserva o **cliente** ou o **admin** (o admin pode tudo), e só quando o comprador tem **CPF** cadastrado. Sem CPF, a API responde 422 pedindo que ele complete o cadastro. A checagem é feita **na reserva**, antes de segurar qualquer assento. O organizador não reserva.
2. Só se reserva com a **venda aberta**: `sales_open_at` <= agora < `starts_at`. Fora disso, 422.
3. Uma reserva tem **um ou mais assentos do mesmo evento**. **Não há limite de assentos por reserva**: a regra de produto não foi definida. Fica anotado como sugestão para o ADR (limitar assentos por compra reduz a disputa na origem).
4. A reserva é **temporária**: `expires_at` = agora + `config('reservations.ttl_minutes')` (padrão 10 min), gravado na criação. Mudar a configuração não afeta reservas em andamento.
5. **Um assento nunca fica em duas reservas ao mesmo tempo.** Se algum assento pedido está ocupado (reserva vigente ou confirmada), **nenhum** é reservado e a resposta é 409 com os ids ocupados. A operação é tudo ou nada.
6. O preço de cada assento é **copiado** no momento da reserva (`price_cents` do setor), e `total_cents` é a soma. Mudar o preço depois não altera reservas existentes.
7. Um cliente pode ter várias reservas ao mesmo tempo. Não há regra de produto contra isso.

### Disponibilidade e expiração

8. **A disponibilidade é decidida pelos dados, na hora da consulta.** Estados de um assento:
   - `sold`: tem item de reserva **confirmada**;
   - `reserved`: tem item de reserva **não confirmada e ainda dentro do prazo** (`expires_at` > agora);
   - `available`: qualquer outro caso, **inclusive o de reserva vencida que ainda não foi limpa**.
9. Toda consulta de disponibilidade usa **a mesma condição**, definida em um só lugar (um scope do model). A listagem de assentos e a reserva não podem ter versões próprias.
10. **Nenhuma rotina agendada participa da correção da disponibilidade.** Uma reserva vencida libera o assento no instante em que `expires_at` passa. A rotina da seção 8 só limpa o que sobrou e atualiza os indicadores.
11. O estado da reserva é **deduzido das datas**, sem coluna `status`:
    - `confirmed`: `confirmed_at` preenchido e `cancelled_at` vazio;
    - `cancelled`: `cancelled_at` preenchido;
    - `expired`: sem `confirmed_at` e com `expires_at` <= agora;
    - `pending`: sem `confirmed_at` e com `expires_at` > agora.
12. Reservas **não confirmadas e vencidas** não guardam os assentos que seguraram: os itens são apagados. Fica o cabeçalho (quem, evento, quando, quantos assentos, valor), suficiente para contar e reportar. É uma escolha de minimização de dados e de custo de armazenamento.

### Confirmação (webhook)

13. A confirmação simula o **webhook de um provedor de pagamento**. Ela não usa o login do cliente: autentica por **token compartilhado** no cabeçalho, definido no `.env` (`PAYMENT_WEBHOOK_TOKEN`). Num sistema real, o token seria gerado e guardado em banco, ou o webhook teria assinatura (HMAC do corpo com timestamp), o que também barraria replay. Registrar isso no DECISIONS.md.
14. Token ausente, errado, ou **não configurado** responde 401. Um token vazio no `.env` nunca autentica. A comparação usa `hash_equals`. Como o admin pode tudo, a rota também aceita o **login de um admin** (token Sanctum de usuário com a role `admin`) no lugar do token do webhook, para confirmar manualmente. As regras 15 a 18 valem igual nos dois casos. Cliente e organizador logados **não** confirmam.
15. Confirmar é **idempotente**: um webhook repetido para uma reserva já confirmada responde 200 com o mesmo resultado e **não cria outros ingressos**.
16. **Webhook depois do vencimento responde 409** e não confirma (o assento pode já estar com outra pessoa). Num sistema real, isso exigiria estorno. É um limite documentado.
17. Confirmar uma reserva cancelada responde 409.
18. Ao confirmar, é gerado **um ingresso por assento**, na mesma transação em que `confirmed_at` é gravado. Ou tudo, ou nada.

### Ingresso

19. O ingresso tem um **código único e aleatório** (128 bits, em hexadecimal), imprevisível e sem dado pessoal. O **QR code contém só esse código**.
20. O ingresso guarda **cópia própria do CPF do comprador**, criptografada, mais o `cpf_hash` (HMAC, como em `users`), copiados no momento da confirmação. Assento e evento também ficam no ingresso.
21. O ingresso continua **válido mesmo que o cliente seja removido**, e o **assento continua vendido**: a remoção anonimiza o cadastro (soft delete) e a compra confirmada depende só dos próprios dados (reserva, itens e ingressos).
22. **Retenção (LGPD):** o sistema **não retém ingresso de evento passado**. Passado o `starts_at` do evento, os **ingressos** dele são apagados (o CPF vai junto). A **reserva confirmada e os itens dela são mantidos**, e com eles o ingresso pode ser **regerado** depois, se for preciso. Se o cliente já tiver sido removido, o ingresso regerado não terá CPF, o que não importa: o QR de um evento passado não é mais validado. Rotina diária (seção 8).
23. O CPF nunca aparece completo em respostas (sempre mascarado), nunca é registrado em logs e nunca é enviado a serviços externos.
24. A API **gera a imagem do QR** (`GET /tickets/{ticket}/qr`). Quem confere o ingresso na entrada consulta o código; a rota de uso do ingresso não faz parte desta spec.

### Cancelamento

25. Só uma reserva **confirmada** pode ser cancelada. Cancela a **reserva inteira** (todos os assentos).
26. Cancelar grava `cancelled_at`, **apaga os ingressos** (invalida) e **apaga os itens**, o que libera os assentos para venda no mesmo instante.
27. Cancelar é permitido ao **cliente dono** e ao **admin**. O cliente só cancela **dentro do prazo**; o admin cancela **a qualquer momento**.
28. **Prazo para cancelar (configurável):** o cliente pode cancelar até `starts_at` menos `config('reservations.cancellation_deadline_days')` dias (`RESERVATION_CANCELLATION_DEADLINE_DAYS`, padrão **0**). Com `0`, vale até o início do evento; com `1`, até 24 horas antes do início, e assim por diante. O prazo é contado em múltiplos de 24 horas a partir de `starts_at` (UTC), sem depender de fuso. Depois do prazo, 422 com `message`. O enunciado não define essa regra: por isso o valor é configuração, e não código.
29. O cabeçalho da reserva cancelada continua existindo para os relatórios.

### Remoção de cliente (ajuste em `clientes`)

30. Ao remover um cliente, **só as reservas ainda não confirmadas** dele são encerradas: os itens são apagados (esses assentos eram apenas segurados, não comprados) e `expires_at` = agora, e elas passam a contar como expiradas na rotina.
31. **Compras confirmadas não são tocadas**: a reserva, os itens e os ingressos continuam como estão, os **assentos continuam vendidos** e os ingressos continuam válidos (regra 21). Remover o cliente nunca libera um assento já comprado.

### Indicadores

32. O **evento** e o **cliente** têm quatro indicadores:
    - `reservations_count`: reservas criadas;
    - `confirmed_count`: reservas confirmadas (não diminui quando há cancelamento);
    - `cancelled_count`: reservas confirmadas que foram canceladas;
    - `expired_count`: reservas que venceram sem confirmação.

    Em andamento = reservas − confirmadas − expiradas.
33. **Só a rotina da seção 8 escreve nos indicadores.** Reservar, confirmar e cancelar **não** os alteram. Assim não há uma linha quente de contador na hora da disputa, e uma só execução por vez concilia os dados.
34. A rotina **recalcula** os indicadores a partir das datas das reservas (não soma +1). É idempotente e se corrige sozinha se uma execução falhar no meio.
35. **Consequência assumida:** os quatro indicadores têm **atraso** de até o intervalo da rotina (padrão 5 min). A API informa quando foram atualizados (`updated_at`). A disponibilidade dos assentos não depende deles e é exata.

## 3. Permissões

| Ação | Admin | Cliente dono | Outro cliente | Organizador |
|---|---|---|---|---|
| Reservar | sim (precisa de CPF) | sim | n/a | não (403) |
| Listar e ver reservas | todas | só as próprias | 404 | não |
| Confirmar (webhook) | sim, pelo login ou pelo token | não, só o token do webhook | só o token do webhook | só o token do webhook |
| Cancelar | sim, sem prazo | sim, dentro do prazo | 404 | não |
| Listar e ver ingressos, ver o QR | todos | só os próprios | 404 | não |
| Indicadores do evento | sim | não | não | só o dono do evento |
| Indicadores do cliente | sim | os próprios | 403 | não |

Policies ligadas a Gates nomeados `reservations.*` e `tickets.*`, como em organizadores e clientes. O admin passa pelo `Gate::before`, como em todo o sistema, sem exceção. Recursos de outro cliente respondem **404** (não vazam existência). Não existe exclusão de reserva: o que desfaz uma compra é o cancelamento.

## 4. Endpoints

Prefixo `/api/v1`. Controllers: `ReservationController`, `TicketController`, `PaymentWebhookController`, mais as rotas de indicadores em `EventController` e `CustomerController`.

### `POST /events/{event}/reservations` (cliente ou admin, `auth:sanctum`)

| Campo | Regra |
|---|---|
| `seat_ids` | obrigatório, array com ao menos 1 item, ids inteiros e distintos, todos de assentos **do evento** |

- **201**: `ReservationResource` (com itens e `expires_at`).
- **401** / **403** / **404** (evento).
- **409** (`message` e `seat_ids`): algum assento ocupado.
- **422**: sem CPF (pede completar o cadastro), venda ainda não aberta ou já encerrada, assento que não é do evento.

### `GET /reservations` (`auth:sanctum`)

Query: `state` (`pending`, `confirmed`, `cancelled`, `expired`), `event_id`, `page`, `per_page` (1 a 100; padrão 15). Cliente vê só as próprias; admin vê todas.

- **200**: lista paginada de `ReservationResource`.

### `GET /reservations/{reservation}` (`auth:sanctum`)

- **200**: `ReservationResource` (com itens e ingressos). **404** para a reserva de outro cliente.

### `POST /webhooks/reservations/{reservation}/confirm` (token do webhook ou admin)

Cabeçalho `Authorization: Bearer <PAYMENT_WEBHOOK_TOKEN>`. O admin pode usar o próprio token de login no mesmo cabeçalho. Sem corpo.

- **200**: `ReservationResource` com os `tickets`. Também na repetição (idempotente).
- **401**: token ausente, errado ou não configurado (e que não seja de um admin). **403**: usuário logado que não é admin. **404**: reserva inexistente.
- **409**: reserva vencida ou cancelada.

A Scramble documenta o esquema de autenticação desta rota separado do Bearer do login.

### `POST /reservations/{reservation}/cancel` (`auth:sanctum`)

- **200**: `ReservationResource` já cancelada (sem itens nem ingressos). **404** para a reserva de outro cliente ou de quem não é dono dela.
- **422** (`message`): a reserva não está confirmada (pendente, expirada ou já cancelada), ou o prazo de cancelamento do cliente já terminou (regra 28). O admin não tem prazo.

### `GET /tickets` (`auth:sanctum`)

Query: `event_id`, `page`, `per_page`. Cliente vê só os próprios.

- **200**: lista paginada de `TicketResource`.

### `GET /tickets/{ticket}` (`auth:sanctum`)

- **200**: `TicketResource`. **404** para o ingresso de outro cliente.

### `GET /tickets/{ticket}/qr` (`auth:sanctum`)

- **200**: imagem **SVG** (`image/svg+xml`) do QR; o conteúdo é só o código do ingresso. **404** para o ingresso de outro cliente.

### `GET /events/{event}/stats` (dono do evento ou admin)

- **200**: os quatro indicadores, os em andamento e `updated_at` (`null` enquanto nenhuma conciliação rodou). **403** / **404**.

### `GET /customers/{customer}/stats` (o próprio cliente ou admin)

- **200**: os quatro indicadores e `updated_at`. **403** / **404**.

### `GET /events/{event}/seats` (alteração em `setores-e-assentos`)

O `status` deixa de ser provisório: devolve `available`, `reserved` ou `sold`, calculado pela regra 8. Ganha o filtro `status`.

## 5. Resources

**`ReservationResource`:** `id`, `event_id`, `state` (regra 11), `seat_count`, `total_cents`, `expires_at`, `confirmed_at`, `cancelled_at`, `created_at`, `items` (`seat_id`, `label`, `sector_name`, `price_cents`) e `tickets` (só nas respostas de ver, confirmar e cancelar).

**`TicketResource`:** `id`, `code`, `event_id`, `reservation_id`, `seat` (`id`, `label`, `row`, `number`, `sector_name`), `price_cents`, `cpf` mascarado (nulo num ingresso regerado sem CPF), `created_at`.

**`StatsResource`:** `reservations`, `confirmed`, `cancelled`, `expired`, `in_progress`, `updated_at`.

## 6. Modelo de dados

Tabela `reservations` (cabeçalho, nunca apagado):

| Coluna | Tipo | Observação |
|---|---|---|
| `id` | bigint, PK | |
| `user_id` | FK `users` | comprador |
| `event_id` | FK `events` | |
| `seat_count` | smallint unsigned | |
| `total_cents` | bigint unsigned | |
| `expires_at` | datetime (UTC) | |
| `confirmed_at`, `cancelled_at` | datetime nulo | a expiração não tem coluna: é `expires_at` já passado, sem confirmação |
| `created_at`, `updated_at` | | |

Índices: `(user_id, created_at)`, `(event_id, created_at)`, `(expires_at)` e `(updated_at)`, para a rotina de conciliação e as consultas de disponibilidade.

Tabela `reservation_items` (um por assento, existe enquanto o assento está seguro ou vendido):

| Coluna | Tipo | Observação |
|---|---|---|
| `id` | bigint, PK | |
| `reservation_id` | FK `reservations`, cascade | |
| `seat_id` | FK `seats` | **único**: o banco garante um item por assento |
| `price_cents` | int unsigned | preço copiado |

Tabela `tickets`:

| Coluna | Tipo | Observação |
|---|---|---|
| `id` | bigint, PK | |
| `reservation_id` | FK `reservations` | |
| `event_id`, `seat_id` | FK | `seat_id` com `event_id` e `reservation_id` formam a identidade do ingresso; **único** em `(reservation_id, seat_id)`: impede ingresso duplicado |
| `user_id` | FK `users` | aponta para o cadastro mesmo anonimizado |
| `price_cents` | int unsigned | preço do assento na emissão (copiado) |
| `code` | char(32) | **único** |
| `cpf` | text nulo | criptografado (`encrypted` cast); nulo só num ingresso regerado depois de o cliente ser removido |
| `cpf_hash` | char(64) nulo | HMAC |
| `created_at` | | |

Tabelas de indicadores, com escrita **só pela rotina**: `event_stats` (`event_id` PK, quatro contadores, `updated_at`) e `customer_stats` (`user_id` PK, quatro contadores, `updated_at`). Ficam separadas de `events` e `users` para não concorrer com a edição dessas linhas.

Tabela `stats_reconciliations`: `started_at` e `finished_at` (com microssegundos) de cada execução, usada como marca da última conciliação. O histórico guarda 7 dias.

**Sem `CHECK`**: regras entre campos ficam nos services. O banco garante só `UNIQUE`, chaves estrangeiras e `NOT NULL`.

## 7. Concorrência (como o assento nunca é vendido duas vezes)

Três camadas, nesta ordem (`StoreReservationService`):

1. **Lock de linha no assento.** A reserva abre uma transação e trava só as linhas de `seats` pedidas, com `SELECT ... FOR UPDATE`, **sempre em ordem crescente de id** (evita deadlock entre pedidos com vários assentos). Quem perde espera o vencedor terminar. A espera é curta: `DB_LOCK_WAIT_TIMEOUT` (padrão 1 s), definida **uma vez por conexão** em `config/database.php`, no lugar dos 50 s do MySQL. Deadlock ou espera esgotada repetem a transação (`attempts: 3`) e, sem tentativas sobrando, viram **409** (nunca 500).
2. **Checagem no dado, já com o lock.** Acha os itens de reservas vencidas e não confirmadas desses assentos (leitura comum), apaga-os **pela chave primária** e confere se ainda sobrou algum item. A leitura que decide é **comum, não travante**, e isso é de propósito: um `FOR UPDATE` (ou um `DELETE ... WHERE seat_id IN (...)`) sobre uma chave inexistente faz o InnoDB travar o intervalo do índice único, e dois pedidos de assentos livres diferentes ficam esperando um o gap do outro (deadlock). Foi medido no MySQL. A leitura comum é segura porque o snapshot da transação só nasce depois do lock, então enxerga tudo o que o vencedor anterior já gravou.
3. **`UNIQUE(seat_id)` em `reservation_items`**: a rede de segurança, no banco. Se qualquer caminho passar pelas camadas acima, a violação do `UNIQUE` (1062) vira 409. A constraint vale para reserva **e** venda, já que o mesmo item serve para as duas.

**Confirmar x liberar um assento vencido.** Quem libera um item vencido reavalia a condição no próprio `DELETE` (dado atual): se uma confirmação acabou de ser gravada, ele espera o lock da reserva e então **não** apaga o item. A confirmação, por sua vez, trava a reserva, confere o prazo **depois** do lock e confere que os itens continuam lá (`seat_count`). Assim, uma compra confirmada nunca perde o assento.

A confirmação trava a linha da reserva (`FOR UPDATE`), grava `confirmed_at` e cria os ingressos na mesma transação. Dois webhooks simultâneos para a mesma reserva se serializam, e o segundo só devolve o resultado.

**Regra geral das remoções:** itens, ingressos e reservas são apagados ou atualizados **pela chave primária**, depois de achados com uma leitura comum. Um `DELETE`/`UPDATE ... WHERE <coluna indexada>` faria varredura de índice e travaria intervalos (gap locks), podendo bloquear reservas novas ou formar deadlock.

**Redis:** fora desta spec. Um semáforo por assento só serviria para recusar cedo e aliviar carga; não faz parte da garantia. Entra depois, se o teste de carga mostrar necessidade, com o banco como fonte da verdade e comportamento seguro se o Redis cair.

## 8. Rotinas agendadas

Registradas no scheduler (`routes/console.php`):

**Conciliação de reservas** (`reservations:reconcile`, padrão **a cada 5 minutos**, configurável em `reservations.reconcile_every_minutes` / `RESERVATIONS_RECONCILE_EVERY_MINUTES`, com valores que dividem 60). **Uma execução por vez**: `withoutOverlapping`, `onOneServer` e um lock no cache dentro do serviço (rodar o comando à mão durante uma execução agendada não faz nada).

1. apaga, em lotes de 1.000, os **itens** das reservas **sem `confirmed_at` e com `expires_at` <= agora**. A reserva em si (o cabeçalho) **continua existindo**: ela segue na lista do cliente como expirada e é a base dos indicadores. O `DELETE` reavalia a condição, então uma confirmação concorrente nunca perde itens. A paginação é por "id maior que o último visto" (`chunkById`), então o laço sempre avança e termina;
2. **recalcula os indicadores** dos eventos e clientes afetados desde a última execução concluída: os de reservas com `updated_at` >= o início daquela execução **ou** não confirmadas com `expires_at` dentro da janela entre aquela execução e agora (as que acabaram de vencer, sem nenhuma outra mudança). Há uma folga de 1 minuto na marca d'água, para cobrir transações que gravaram um pouco antes e confirmaram um pouco depois (o custo é recontar uma vez a mais o que acabou de mudar). Na primeira execução, todos. A contagem é por agregação sobre as datas: `confirmadas` = com `confirmed_at`, `canceladas` = com `cancelled_at`, `expiradas` = **sem** `confirmed_at` e com `expires_at` <= agora;
3. registra a execução em `stats_reconciliations`.

Não há coluna "expirada": uma reserva expirada é só uma reserva não confirmada com `expires_at` no passado. A rotina é idempotente (apagar itens que já não existem e recalcular contagens não muda nada). Se atrasar ou parar por um período, **nada fica incorreto** além dos indicadores: os assentos continuam liberados pela data, e quem reserva apaga o item vencido do próprio assento.

**Retenção de ingressos** (`tickets:purge-past-events`, uma vez por dia às 03:00): apaga os **ingressos** (e o CPF deles) dos eventos com `starts_at` já passado, em lotes. Reservas confirmadas e itens ficam.

## 9. Configuração

- `reservations.ttl_minutes` (já existe).
- `reservations.reconcile_every_minutes` (`RESERVATIONS_RECONCILE_EVERY_MINUTES`, padrão 5).
- `reservations.cancellation_deadline_days` (`RESERVATION_CANCELLATION_DEADLINE_DAYS`, padrão 0): dias antes de `starts_at` até quando o cliente pode cancelar.
- `DB_LOCK_WAIT_TIMEOUT` (`config/database.php`, padrão 1): segundos que uma consulta espera por um lock de linha antes de desistir.
- `services.payments.webhook_token` (`PAYMENT_WEBHOOK_TOKEN`). O `.env.example` traz um valor de desenvolvimento, e o ambiente real deve trocá-lo.

Dependência nova: `bacon/bacon-qr-code`, escolhida porque o container não tem GD nem Imagick: gera o QR em **SVG**, em PHP puro.

## 10. Erros

Os 401, 403, 404, 405 e 429 seguem o padrão `{ "message" }` já existente. O **409** de assento ocupado, disputado ou em deadlock é `{ "message", "seat_ids" }` (`SeatUnavailableException`). O **409** de estado (confirmar reserva vencida ou cancelada) é `{ "message" }` (`ConflictException`). Regras de negócio simples seguem como `BusinessRuleException` (422). Quem não está autenticado recebe sempre 401, nunca um redirecionamento para tela de login, mesmo num `GET` sem `Accept: application/json`.

## 11. Casos de teste esperados (Pest, MySQL)

- **Reserva:** sucesso (201, prazo, preço copiado, total); vários assentos; assento ocupado devolve 409 com os ids e **nenhum** assento é reservado; sem CPF dá 422; venda não aberta e encerrada dão 422; assento de outro evento dá 422; organizador não reserva (403); admin reserva (com CPF; sem CPF dá 422); não autenticado dá 401.
- **Vencimento:** reserva vencida não limpa libera o assento (outro cliente reserva e o `UNIQUE` não atrapalha); listagem mostra `available`; a reserva antiga não reaparece.
- **Concorrência:** violação do `UNIQUE`, deadlock e espera de lock esgotada viram 409, não 500 (simulados); a liberação de um assento vencido não apaga o item de uma compra confirmada nesse meio tempo (simulado). A disputa em paralelo de verdade (50 pedidos, 10 assentos) é verificada no teste de carga.
- **Webhook:** token ausente, errado e não configurado dão 401; confirma e gera um ingresso por assento; **repetido não duplica**; vencida e cancelada dão 409; reserva inexistente dá 404; admin logado confirma; cliente e organizador logados não confirmam (403); dois webhooks simultâneos geram um único conjunto de ingressos.
- **Ingresso:** código único e imprevisível, CPF criptografado e mascarado na resposta, hash gravado; QR gerado só com o código; só o dono vê (404 para outro).
- **Cancelamento:** libera os assentos na hora (outro cliente reserva); ingressos apagados; não confirmada dá 422; já cancelada dá 422; dono e admin podem, outro cliente recebe 404.
- **Prazo de cancelamento:** com o padrão `0`, o cliente cancela até `starts_at` e recebe 422 depois; com `1`, recebe 422 a menos de 24 h do início; o admin cancela fora do prazo.
- **Remoção de cliente:** reservas **pendentes** liberam os assentos; reserva **confirmada**, itens e ingressos ficam intactos, o assento continua vendido (outro cliente **não** consegue reservá-lo) e o ingresso continua válido com o CPF próprio.
- **Rotina de conciliação:** apaga os itens vencidos e mantém o cabeçalho; nunca apaga item de compra confirmada (mesmo com o prazo original vencido); os quatro indicadores batem com a recontagem pelas datas; rodar duas vezes não distorce; uma reserva que só venceu, sem outra mudança, é contada na execução seguinte; só recalcula o que mudou desde a última execução; não roda em duplicidade; a disponibilidade dos assentos é a mesma antes e depois da limpeza; agenda no intervalo configurado.
- **Rotina de retenção:** apaga os ingressos de evento passado (inclusive acima de um lote, 1.001), mantém reserva confirmada e itens, e preserva os ingressos de eventos futuros.
- **Indicadores:** só o dono do evento e o admin leem os do evento; o cliente lê os próprios.
- **Listagem de assentos:** `status` correto (`available`, `reserved`, `sold`) e filtro `status`.
- **Documentação:** as rotas aparecem em `/docs/api`, e o webhook tem o esquema de segurança próprio.

## 12. Interpretações adotadas

1. **Prazo de cancelamento em horas:** "0 dias" vale até `starts_at` e "1 dia" até 24 horas antes, em UTC, sem depender do fuso. Se a intenção for "até o fim do dia civil do evento", é outra conta.
2. **Admin cancela sem prazo:** "o admin pode tudo" foi lido como isento do prazo configurável.
3. **Admin confirma pelo login:** poder confirmar manualmente, usando o próprio token no mesmo endpoint do webhook.

## 13. Decisões já confirmadas

1. Reservar só com CPF, exigido na reserva. O admin também reserva.
2. Sem limite de assentos por reserva (anotado como sugestão de produto para o ADR).
3. Disponibilidade decidida pela data, e rotina agendada só para limpeza e indicadores, a cada 5 min configurável.
4. Reserva não confirmada não guarda os assentos que segurou, e o cabeçalho serve para contagem.
5. Confirmação por webhook com token no `.env`, idempotente, e 409 quando chega depois do vencimento.
6. QR com código único do ingresso e imagem gerada pela API. CPF só na cópia do ingresso, criptografado.
7. Quatro indicadores no evento e no cliente, escritos só pela rotina.
8. Cancelamento inclui apagar os ingressos e liberar os assentos, com prazo configurável (padrão 0 dia).
9. Remover cliente nunca libera assento de compra confirmada; só as reservas pendentes são encerradas.
10. Ingressos de eventos passados são apagados; a reserva confirmada fica, e o ingresso pode ser regerado.
11. Notificação fica para a spec seguinte.

## 14. Limitações conhecidas

- Os indicadores têm atraso de até o intervalo da conciliação (`updated_at` informa quando foram calculados). A disponibilidade dos assentos é exata.
- Cada conciliação reconta por agregação todas as reservas dos eventos afetados. Com dezenas de milhares de reservas por evento é barato; com milhões, o próximo passo seria um contador incremental (assunto para o ADR).
- O pagamento que chega depois do vencimento é recusado (409); num sistema real isso exigiria estorno.
- O token do webhook é compartilhado e fixo no `.env`. Em produção, gerado e guardado em banco, ou substituído por assinatura HMAC do corpo com timestamp.
- Não há limite de assentos por reserva (regra de produto não definida): um único pedido pode tentar travar muitas linhas. Limitar reduziria a disputa na origem.
- O deadlock real só aparece sob muita carga; os testes simulam a tradução do erro para 409.
