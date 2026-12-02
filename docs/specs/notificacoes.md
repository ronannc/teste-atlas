# Spec: Notificações ao comprador

Status: **rascunho, aguardando aprovação**

## 1. Objetivo

Avisar o comprador, por e-mail, quando a compra é **confirmada**, entregando todos os ingressos dela. O envio **não** acontece na confirmação nem na API: ele é feito por um **job separado**, na fila, que chama por HTTP o **provedor de notificação** (segundo container, instável de propósito).

O que esta spec garante, mesmo com o provedor falhando, demorando, duplicando ou ficando fora do ar:

- a compra **nunca** depende do provedor (confirmar e reservar não esperam nem falham por causa dele);
- o comprador **nunca fica sem notificação em silêncio**: toda falha fica registrada e visível;
- o comprador **nunca recebe ingressos diferentes** para a mesma compra (toda cópia do e-mail traz os mesmos códigos);
- o sistema **não fica chamando um provedor que está fora do ar** a cada nova compra.

Reserva, confirmação e ingresso: spec `reserva-e-checkout`. Fora desta spec: teste de carga, README, DECISIONS.md e ADR.

## 2. O que o enunciado pede (e o que não pede)

O enunciado exige a notificação **ao confirmar a compra** ("gera um ingresso e precisa notificar o comprador"). **Não exige** avisar no cancelamento. Por isso:

- esta spec implementa **só a notificação de confirmação** (`ticket_issued`);
- a tabela guarda o `type`, então avisar o cancelamento (`purchase_cancelled`, que o provedor já suporta) depois é acrescentar um tipo e uma chamada, sem mudar o desenho.

## 3. Regras de negócio

### Quando e quantas

1. Toda compra **confirmada** gera **uma** notificação. É **um e-mail por reserva**, com **todos os ingressos** dela (a confirmação é tudo ou nada, então vai tudo junto para o mesmo e-mail).
2. A notificação é **idempotente**: no máximo uma por `(reserva, tipo)`, garantido por `UNIQUE`. Um webhook de confirmação repetido não cria outra.
3. A notificação é registrada **na mesma transação** que emite os ingressos (padrão outbox). Ou a compra confirmada e a notificação existem juntas, ou nenhuma existe. Isso garante que nenhuma compra confirmada fique sem notificação por causa de uma falha na fila.
4. Depois do commit, a confirmação **despacha** o job. Se o despacho falhar (por exemplo, o Redis fora do ar), a confirmação continua 200 e a notificação fica `pending`: a varredura (regra 20) a despacha depois.

### Entrega e estados

5. Estados: `pending` (a enviar ou a reenviar), `sent` (o provedor respondeu 2xx), `failed` (esgotou as tentativas ou erro permanente) e `skipped` (não há para quem enviar, regra 17).
6. **`sent` só é gravado com o 2xx do provedor.** Qualquer outra coisa não conta como entregue.
7. O envio é feito pelo job `SendNotificationJob`, em uma fila própria (`notifications`), **uma notificação por job**. Os erros do provedor **não** viram exceção do job: o resultado é gravado na tabela (tentativas, próxima tentativa, último erro), que é o que fica visível. Só erro inesperado do nosso código cai em `failed_jobs`.
8. **Só um envio por vez para a mesma notificação:** o job a "reivindica" com uma atualização atômica (`locked_until`). Dois jobs da mesma notificação (por redespacho da varredura, por exemplo) nunca chamam o provedor ao mesmo tempo.

### Instabilidade do provedor

9. **Tempo limite curto**: `NOTIFICATION_TIMEOUT_SECONDS` (padrão **3 s**, o tempo **total** da chamada, conexão inclusa). O provedor é síncrono e instável de propósito: as chamadas normais levam até ~0,8 s e os picos de lentidão levam de 5 a 12 s, então o tempo limite separa bem os dois casos. Prende o worker por pouco tempo.
10. **Erros que repetem** (`attempts` + 1, nova tentativa com espera crescente): tempo limite, falha de conexão, 5xx e 429. **Erros permanentes** (outro 4xx, como 422 por payload inválido) viram `failed` na hora, porque repetir não adianta.
11. **Tentativas e espera** (configuráveis): até **6 tentativas**, com espera de **10 s, 30 s, 2 min, 10 min e 30 min** entre elas. Esgotadas, a notificação vira `failed`.
12. **Duplicidade (at-least-once):** não existe entrega exatamente uma vez com um provedor que não deduplica. Um tempo limite pode acontecer **depois** de o provedor já ter enviado, e a repetição gera um segundo e-mail; o próprio provedor também duplica por conta própria. O que garantimos é que **toda cópia traz os mesmos códigos de ingresso**, então o comprador nunca fica com ingressos diferentes para a mesma compra. O cabeçalho `Idempotency-Key` (o uuid da notificação) acompanha cada chamada para correlação nos logs do provedor. Este é um limite documentado, não um defeito.

### O que acontece depois de esgotar as tentativas

13. A notificação fica **`failed`**, com o último erro e o horário, **visível** na API de administração. **A compra e os ingressos continuam válidos** e o comprador os vê normalmente em `GET /tickets`.
14. O admin pode **reenviar**: `POST /notifications/{id}/retry` e o comando `notifications:retry-failed`. O reenvio volta a notificação para `pending` com as tentativas zeradas.
15. Cada falha é registrada em log (aviso), **sem dado pessoal**: o e-mail aparece mascarado e o CPF nunca entra.

### Falha prolongada: circuit breaker

16. **O circuito abre** (e o provedor deixa de ser chamado) quando:
    - o provedor responde **503 com `Retry-After`** (é o modo "fora do ar" do `artisan down`): abre **na hora**, pelo tempo do `Retry-After` (limitado a `NOTIFICATION_BREAKER_MAX_OPEN_SECONDS`, padrão 300 s); ou
    - há **5 falhas seguidas** (`NOTIFICATION_BREAKER_THRESHOLD`) de tempo limite, conexão ou 5xx. Um sucesso zera a contagem. As falhas aleatórias do provedor (30%) quase nunca somam 5 seguidas, e um provedor realmente caído soma em segundos. Fica aberto por `NOTIFICATION_BREAKER_COOLDOWN_SECONDS` (padrão **60 s**).
    Erro permanente (4xx) **não** conta.
17. **Enquanto o circuito está aberto**, o job **não chama o provedor**: ele se reagenda para o instante em que o circuito pode reabrir, **sem gastar tentativa** (o `attempts` não muda). Assim uma fila de milhares de notificações não martela o provedor, e a espera não esgota as tentativas de ninguém.
18. **Passado o tempo**, o circuito fica **meio aberto**: **uma única** chamada de prova passa (controlada por um lock). Se der certo, o circuito **fecha** e a fila volta a andar; se falhar, **reabre** pelo mesmo tempo.
19. O estado do circuito vive no **Redis** (cache). Se o Redis estiver fora, o breaker falha **aberto para a chamada, mas fechado para a compra**: os jobs não rodam (a fila também é Redis) e a notificação segue `pending` no banco, sem afetar nenhuma compra. A varredura retoma quando o Redis voltar.
20. **Varredura** (`notifications:dispatch-pending`, agendada **a cada minuto**, uma execução por vez): redespacha as notificações `pending` com `next_attempt_at` vencido e sem reivindicação ativa. É a rede de segurança para despacho perdido e para o Redis reiniciado. Notificações já enfileiradas e no futuro não são tocadas.

### Destinatário e dados enviados

21. O destinatário é o **e-mail do comprador** (`users.email`). Se o cliente foi removido e anonimizado (e-mail `*@anonimizado.invalid`) antes do envio, a notificação vira **`skipped`** com o motivo, e o ingresso continua válido.
22. O provedor recebe **só**: destinatário, tipo e, em `data`, `event_name`, `venue`, `starts_at` e a lista de ingressos (`code`, `label` e `sector_name`). **Nunca o CPF**, nunca o nome do comprador.
23. **Mudança no contrato do provedor** (que já existe): hoje `data.ticket_code` aceita um único código. Para um e-mail por reserva, o provedor passa a receber `data.tickets` (lista, ao menos 1 item) no tipo `ticket_issued`, e o e-mail lista todos os ingressos. O tipo `purchase_cancelled` não muda. É uma alteração pequena no `provider/` (request, view do e-mail e teste).

### Visibilidade (Fase 4)

24. **Saúde da comunicação**, só para o admin: `GET /notifications/health` devolve o estado do circuito (`closed`, `open`, `half_open`, quando abriu e quando pode reabrir, falhas seguidas, último erro), o total de notificações por estado, a **idade da notificação pendente mais antiga**, o horário do último sucesso e da última falha.
25. **Listagem**, só para o admin: `GET /notifications` (filtros por `status` e `reservation_id`, paginada), para achar o que falhou e reenviar.

## 4. Permissões

Tudo de administração é **só do admin** (sem permissions novas: o admin passa por `Gate::before`, só pela role). Cliente e organizador recebem 403. A confirmação (webhook) continua a mesma.

| Ação | Admin | Cliente | Organizador |
|---|---|---|---|
| Ver a saúde da comunicação | sim | 403 | 403 |
| Listar notificações | sim | 403 | 403 |
| Reenviar uma notificação `failed` | sim | 403 | 403 |

## 5. Endpoints

Prefixo `/api/v1`, todos com `auth:sanctum`. Controller: `NotificationController`.

### `GET /notifications/health` (admin)

- **200**: `{ circuit: { state, opened_at, reopens_at, consecutive_failures, last_error }, totals: { pending, sent, failed, skipped }, oldest_pending_age_seconds, last_success_at, last_failure_at }`. **401** / **403**.

### `GET /notifications` (admin)

Query: `status` (`pending`, `sent`, `failed`, `skipped`), `reservation_id`, `page`, `per_page` (1 a 100; padrão 15). Mais recentes primeiro.

- **200**: lista paginada de `NotificationResource`. **401** / **403** / **422**.

### `POST /notifications/{notification}/retry` (admin)

Reenvia uma notificação `failed`: volta para `pending` com as tentativas zeradas e despacha o job.

- **200**: `NotificationResource`. **401** / **403** / **404**.
- **422** (`message`): a notificação não está `failed`.

## 6. Resources

**`NotificationResource`:** `id`, `uuid`, `reservation_id`, `type`, `status`, `attempts`, `next_attempt_at`, `sent_at`, `failed_at`, `last_error` (texto curto, sem dado pessoal), `created_at`.

O destinatário **não** aparece nas respostas.

## 7. Modelo de dados

Tabela `notifications`:

| Coluna | Tipo | Observação |
|---|---|---|
| `id` | bigint, PK | |
| `uuid` | char(36) | **único**; vai no cabeçalho `Idempotency-Key` |
| `reservation_id` | FK `reservations` | |
| `user_id` | FK `users` | quem recebe |
| `type` | varchar(30) | hoje só `ticket_issued` |
| `status` | varchar(10) | `pending`, `sent`, `failed`, `skipped` |
| `attempts` | smallint unsigned | só conta chamadas feitas ao provedor |
| `next_attempt_at` | datetime nulo | quando o envio pode ser tentado |
| `locked_until` | datetime nulo | reivindicação do job (regra 8) |
| `last_error` | varchar(255) nulo | tipo do erro, sem dado pessoal |
| `sent_at`, `failed_at` | datetime nulo | |
| `created_at`, `updated_at` | | |

Índices: **único** `(reservation_id, type)` (idempotência) e `(status, next_attempt_at)` (varredura e painel).

Sem `CHECK`: as regras ficam nos services.

## 8. Como funciona (resumo técnico)

- `ConfirmReservationService` (já existente) passa a criar a linha de `notifications` dentro da transação que emite os ingressos, e despacha `SendNotificationJob` **depois do commit**, sem deixar o despacho derrubar a confirmação.
- `SendNotificationJob` (fila `notifications`): reivindica a notificação (atualização atômica por chave primária), consulta o circuito, monta o payload, chama o provedor (`Http::timeout(3)`), e grava o resultado: `sent`, nova tentativa agendada (o próprio job se redespacha com `delay`), `failed` ou reagendamento por circuito aberto.
- `NotificationCircuitBreaker` (service, estado no Redis): `isOpen()`, `recordSuccess()`, `recordFailure()`, `openUntil()` e o lock da chamada de prova.
- `DispatchPendingNotificationsService` + comando `notifications:dispatch-pending` (agendado a cada minuto, `withoutOverlapping`, `onOneServer`).
- `RetryNotificationService` + comando `notifications:retry-failed`.
- O worker passa a escutar a fila `notifications` além da `default` (`--queue=notifications,default`).
- Provedor: a mudança de contrato da regra 23.

## 9. Configuração

`config/notifications.php`, com variáveis no `.env`:

- `NOTIFICATION_PROVIDER_URL` (já existe): `http://provider:8080`, nome do serviço na rede do Docker (nunca localhost nem IP fixo).
- `NOTIFICATION_TIMEOUT_SECONDS` (3): tempo limite total da chamada.
- `NOTIFICATION_MAX_ATTEMPTS` (6) e `NOTIFICATION_BACKOFF_SECONDS` (`10,30,120,600,1800`).
- `NOTIFICATION_BREAKER_THRESHOLD` (5), `NOTIFICATION_BREAKER_COOLDOWN_SECONDS` (60) e `NOTIFICATION_BREAKER_MAX_OPEN_SECONDS` (300).

Para reproduzir a Fase 4: `make provider-down` liga o modo fora do ar (503 com `Retry-After`) e `make provider-up` desliga.

## 10. Erros

Seguem o padrão `{ "message" }`. Reenviar uma notificação que não está `failed` é regra de negócio (422, `BusinessRuleException`).

## 11. Casos de teste esperados (Pest, MySQL, `Http::fake`)

- **Registro (outbox):** confirmar cria uma notificação `pending` na mesma transação dos ingressos; a confirmação repetida não cria outra (`UNIQUE`); se a confirmação falha, nenhuma notificação é criada; se o despacho do job falha (fila fora), a confirmação continua 200 e a notificação fica `pending`.
- **Envio:** 2xx marca `sent` com `sent_at`; o payload tem destinatário, tipo, dados do evento e **todos** os ingressos da reserva, e **não** contém o CPF nem o nome; o `Idempotency-Key` é o uuid; o provedor é chamado pelo nome do serviço, não por localhost.
- **Erros que repetem:** 500, 503 sem `Retry-After`, tempo limite e falha de conexão aumentam `attempts` e agendam a próxima tentativa na espera certa; 429 repete.
- **Erro permanente:** 422 vira `failed` sem repetir.
- **Esgotou as tentativas:** na 6ª falha vira `failed`, com o último erro e `failed_at`, e a compra e os ingressos continuam válidos.
- **Dois jobs da mesma notificação** só fazem uma chamada (reivindicação).
- **Circuit breaker:** 503 com `Retry-After` abre na hora; 5 falhas seguidas abrem; um sucesso zera a contagem; 4xx não conta; com o circuito aberto o job **não** chama o provedor (`Http::assertNothingSent`) e se reagenda **sem** aumentar `attempts`; depois do tempo, **uma** chamada de prova passa, com sucesso fecha e com falha reabre.
- **Varredura:** redespacha `pending` vencidas, ignora as futuras, as `sent`, `failed` e `skipped`, e as com reivindicação ativa.
- **Removido:** cliente anonimizado vira `skipped` e o ingresso continua válido.
- **Reenvio:** admin reenvia `failed` (volta a `pending` com tentativas zeradas); reenviar `sent` ou `pending` dá 422; cliente e organizador recebem 403.
- **Saúde e listagem:** só o admin; os números batem com o banco; o destinatário não aparece.
- **Documentação:** as rotas aparecem em `/docs/api`.
- **Provedor:** aceita a lista `data.tickets`, renderiza todos no e-mail e rejeita `ticket_issued` sem ingressos.
- **Integração real (manual, documentada no README):** com a stack no ar, confirmar uma compra e ver o e-mail no Mailpit; `make provider-down`, confirmar várias compras e ver o circuito abrir e as notificações esperarem, sem chamadas; `make provider-up` e ver a fila escoar.

## 12. Limitações conhecidas

- **E-mail duplicado é possível:** o provedor duplica por conta própria (20% das chamadas) e um tempo limite pode repetir um envio que ele já fez. Todas as cópias trazem os mesmos ingressos.
- O circuito vive no Redis: com o Redis fora, nada é enviado até ele voltar (a compra não é afetada).
- O estado `sent` significa "o provedor respondeu 2xx", não "o comprador leu o e-mail".
- Sem notificação de cancelamento (o enunciado não pede).

## 13. Decisões já confirmadas

1. Outbox + job + varredura, com tabela idempotente de notificações.
2. Um e-mail por reserva confirmada, com todos os ingressos, e o provedor passa a aceitar a lista.
3. Tempo limite curto na chamada (o provedor é síncrono de propósito, para testar o tempo limite).
4. Circuit breaker, estado `failed` visível e painel de administração.
5. A compra nunca depende do provedor.

## 14. Pontos para a sua aprovação

1. **Valores padrão:** tempo limite de 3 s, 6 tentativas com espera de 10 s, 30 s, 2 min, 10 min e 30 min, e circuito que abre com 5 falhas seguidas ou com 503 + `Retry-After`, por 60 s no mínimo. São configuráveis, mas os padrões são propostas minhas.
2. **Só a confirmação notifica** (o enunciado não pede o cancelamento). O tipo `purchase_cancelled` do provedor fica sem uso por enquanto.
3. **Alterar o provedor** para receber `data.tickets` (lista). É a única mudança no que você já desenvolveu.
