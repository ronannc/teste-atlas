# Spec: Notificações ao comprador

Status: **aprovada**. Envio, outbox, retry, circuit breaker, varredura e reenvio por comando: **implementados**. Observabilidade (Grafana): dashboard e alertas **implementados e provados** com o provedor fora do ar (prova real no README).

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

5. Estados: `pending` (a enviar ou a reenviar), `sent` (o provedor respondeu 2xx), `failed` (esgotou as tentativas ou erro permanente) e `skipped` (não há para quem enviar, regra 21).
6. **`sent` só é gravado com o 2xx do provedor.** Qualquer outra coisa não conta como entregue.
7. O envio é feito pelo job `SendNotificationJob`, em uma fila própria (`notifications`), **uma notificação por job**. Os erros do provedor **não** viram exceção do job: o resultado é gravado na tabela (tentativas, próxima tentativa, último erro), que é o que fica visível. Só erro inesperado do nosso código cai em `failed_jobs`.
8. **Só um envio por vez para a mesma notificação:** o job a "reivindica" com uma atualização atômica por chave primária (`locked_until`). Dois jobs da mesma notificação (por redespacho da varredura, por exemplo) nunca chamam o provedor ao mesmo tempo.

### Instabilidade do provedor

9. **Tempo limite curto**: `NOTIFICATION_TIMEOUT_SECONDS` (padrão **3 s**, o tempo **total** da chamada, conexão inclusa). O provedor é síncrono e instável de propósito: as chamadas normais levam até ~0,8 s e os picos de lentidão levam de 5 a 12 s, então o tempo limite separa bem os dois casos. Prende o worker por pouco tempo.
10. **Erros que repetem** (nova tentativa com espera crescente): tempo limite, falha de conexão, 5xx e 429. **Erros permanentes** (outro 4xx, como 422 por payload inválido) viram `failed` na hora, porque repetir não adianta; o provedor respondeu, então conta como vivo para o circuito.
11. **Tentativas e espera** (configuráveis): até **6 tentativas**, com espera de **10 s, 30 s, 2 min, 10 min e 30 min** entre elas. Esgotadas, a notificação vira `failed`. **Só falhas isoladas gastam tentativa:** uma falha que abre ou mantém aberto o circuito (regra 16) é parte de uma queda do provedor e **não** gasta. Assim, uma queda longa nunca joga notificações em `failed`; elas esperam o circuito e seguem quando o provedor volta.
12. **Duplicidade (at-least-once):** não existe entrega exatamente uma vez com um provedor que não deduplica. Um tempo limite pode acontecer **depois** de o provedor já ter enviado, e a repetição gera um segundo e-mail; o próprio provedor também duplica por conta própria. O que garantimos é que **toda cópia traz os mesmos códigos de ingresso**, então o comprador nunca fica com ingressos diferentes para a mesma compra. O cabeçalho `Idempotency-Key` (o uuid da notificação) acompanha cada chamada para correlação nos logs do provedor. Este é um limite documentado, não um defeito.

### Depois de esgotar as tentativas

13. A notificação fica **`failed`**, com o último erro e o horário, e **visível** no Grafana (seção 8). **A compra e os ingressos continuam válidos** e o comprador os vê normalmente em `GET /tickets`.
14. O reenvio é **por comando**: `php artisan notifications:retry-failed` (todas as `failed`) ou `--id=<n>` (uma). Ele volta a notificação para `pending` com as tentativas zeradas (e o histórico de erro limpo) e despacha o job. É uma atualização atômica que só vale para `failed`. Não há endpoint de administração: o projeto não tem front.
15. Cada falha é registrada em log (aviso), **sem dado pessoal**: o e-mail aparece mascarado e o CPF nunca entra.

### Falha prolongada: circuit breaker

16. **O circuito abre** (e o provedor deixa de ser chamado) quando:
    - o provedor responde **503 com `Retry-After`** (é o modo "fora do ar" do `artisan down`): abre **na hora**, pelo tempo do `Retry-After` (limitado a `NOTIFICATION_BREAKER_MAX_OPEN_SECONDS`, padrão 300 s); ou
    - há **5 falhas seguidas** (`NOTIFICATION_BREAKER_THRESHOLD`) de tempo limite, conexão ou 5xx. Um sucesso zera a contagem. As falhas aleatórias do provedor (30%) quase nunca somam 5 seguidas, e um provedor realmente caído soma em segundos. Fica aberto por `NOTIFICATION_BREAKER_COOLDOWN_SECONDS` (padrão **60 s**).

    Erro permanente (4xx) **não** conta.
17. **Enquanto o circuito está aberto**, o job **não chama o provedor**: ele se reagenda para o instante em que o circuito pode reabrir, **sem gastar tentativa** (o `attempts` não muda). Assim uma fila de milhares de notificações não martela o provedor, e a espera não esgota as tentativas de ninguém.
18. **Passado o tempo**, o circuito fica **meio aberto**: **uma única** chamada de prova passa (controlada por um lock). Se der certo, o circuito **fecha** e a fila volta a andar; se falhar, **reabre** pelo mesmo tempo.
19. O estado do circuito vive no **Redis** (cache). Se o Redis estiver fora, os jobs não rodam (a fila também é Redis) e a notificação segue `pending` no banco, sem afetar nenhuma compra. A varredura retoma quando o Redis voltar.
20. **Varredura** (`notifications:dispatch-pending`, agendada **a cada minuto**, uma execução por vez): redespacha o job de quem continua `pending` e **atrasado** mais que `NOTIFICATION_SWEEP_GRACE_SECONDS` (padrão 120 s), sem reivindicação ativa. É a rede de segurança para despacho perdido (fila fora na confirmação, Redis reiniciado, worker que morreu no meio do envio). A coluna `dispatched_at` impede redespachar o que foi despachado há pouco, para uma fila só atrasada não receber duplicatas. Se a fila estiver fora, a varredura para sem erro e tenta no minuto seguinte.

### Destinatário e dados enviados

21. O destinatário é o **e-mail do comprador** (`users.email`). Se o cliente foi removido (soft delete ou anonimizado) antes do envio, ou a compra foi cancelada antes de o e-mail sair, a notificação vira **`skipped`** com o motivo, e o ingresso continua válido (no caso do cancelamento, ele já foi apagado).
22. O provedor recebe **só**: destinatário, tipo e, em `data`, `event_name`, `venue`, `starts_at` e a lista de ingressos (`code`, `label` e `sector_name`). **Nunca o CPF**, nunca o nome do comprador.
23. **Contrato do provedor** (alterado nesta spec): `ticket_issued` exige `data.tickets` (lista, ao menos 1 item, cada um com `code` e, opcionais, `label` e `sector_name`) no lugar do antigo `data.ticket_code`, e o e-mail lista todos os ingressos. `purchase_cancelled` não mudou.

### Histórico do erro

24. **`last_error` é histórico:** guarda o último problema do provedor e `last_error_at` guarda quando foi. Eles **não** são apagados quando o envio dá certo (só no reenvio manual), para que uma queda que já passou continue visível nos gráficos. O `skipped` grava o motivo em `last_error`, mas **não** `last_error_at`, porque não é um problema do provedor.
25. Uma falha que **abre ou mantém aberto o circuito** grava `last_error` com o prefixo **`circuito aberto`** (ex.: `circuito aberto: provedor fora do ar`). Cada espera com o circuito aberto renova `last_error_at` (o "batimento" da queda), mantendo o motivo original, ou grava só `circuito aberto` se não havia erro antes. Uma falha isolada grava o erro sem o prefixo (`HTTP 500`, `tempo limite`, `falha de conexão`). O prefixo é o que separa, no SQL do Grafana, "provedor fora do ar" de "falha isolada".

## 4. Interfaces

Não há endpoints de administração (o projeto não tem front). A operação é por **comandos** e a visibilidade, pelo **Grafana**:

| Comando | O que faz |
|---|---|
| `notifications:dispatch-pending` | varredura (agendada a cada minuto) |
| `notifications:retry-failed [--id=]` | reenvia as `failed` |

A confirmação (webhook) segue como na spec `reserva-e-checkout`.

## 5. Modelo de dados

Tabela `notifications`:

| Coluna | Tipo | Observação |
|---|---|---|
| `id` | bigint, PK | |
| `uuid` | char(36) | **único**; vai no cabeçalho `Idempotency-Key` |
| `reservation_id` | FK `reservations` | |
| `user_id` | FK `users` | quem recebe |
| `type` | varchar(30) | hoje só `ticket_issued` |
| `status` | varchar(10) | `pending`, `sent`, `failed`, `skipped` |
| `attempts` | smallint unsigned | só falhas isoladas e o sucesso; esperar o circuito não conta |
| `next_attempt_at` | datetime nulo | quando o envio pode ser tentado |
| `dispatched_at` | datetime nulo | último despacho do job (evita duplicatas da varredura) |
| `locked_until` | datetime nulo | reivindicação do job (regra 8) |
| `last_error` | varchar(255) nulo | último problema do provedor (histórico), sem dado pessoal |
| `last_error_at` | datetime nulo | quando o provedor falhou pela última vez |
| `sent_at`, `failed_at` | datetime nulo | |
| `created_at`, `updated_at` | | |

Índices: **único** `(reservation_id, type)` (idempotência) e `(status, next_attempt_at)` (varredura e painéis).

Sem `CHECK`: as regras ficam nos services. Não há tabela de eventos: esta tabela, idempotente, é a fonte da verdade e do Grafana.

## 6. Como funciona (resumo técnico)

- `ConfirmReservationService` cria a linha de `notifications` dentro da transação que emite os ingressos e a despacha **depois do commit**, sem deixar o despacho derrubar a confirmação.
- `NotificationDispatcher` despacha o job (com atraso, se for o caso) e grava `dispatched_at` só quando o despacho funciona.
- `SendNotificationJob` (fila `notifications`, `tries = 1`) chama `SendNotificationService`: reivindica a notificação, consulta o circuito, monta o payload, chama o provedor (`Http::timeout(3)`) e grava o resultado (`sent`, nova tentativa agendada, `failed`, `skipped` ou espera do circuito).
- `NotificationCircuitBreaker` (estado no Redis): `attempt()` devolve a licença de chamada (ou `null`), `recordSuccess()` e `recordFailure()` (que devolve se a falha abriu o circuito).
- `DispatchPendingNotificationsService` + comando `notifications:dispatch-pending`; `RetryNotificationService` + comando `notifications:retry-failed`.
- O worker escuta a fila `notifications` além da `default`.

## 7. Configuração

`config/notifications.php`, com variáveis no `.env`:

- `NOTIFICATION_PROVIDER_URL` (`http://provider:8080`, nome do serviço na rede do Docker, nunca localhost nem IP fixo) e `NOTIFICATION_TIMEOUT_SECONDS` (3, tempo limite **total** da chamada).
- `NOTIFICATION_MAX_ATTEMPTS` (6) e `NOTIFICATION_BACKOFF_SECONDS` (`10,30,120,600,1800`).
- `NOTIFICATION_BREAKER_THRESHOLD` (5), `NOTIFICATION_BREAKER_COOLDOWN_SECONDS` (60) e `NOTIFICATION_BREAKER_MAX_OPEN_SECONDS` (300).
- `NOTIFICATION_SWEEP_GRACE_SECONDS` (120) e `NOTIFICATION_QUEUE` (`notifications`).

Para reproduzir a Fase 4: `make provider-down` liga o modo fora do ar (503 com `Retry-After`) e `make provider-up` desliga.

## 8. Observabilidade (Grafana)

Para perceber que a comunicação com o provedor está com problema, o projeto usa o **Grafana**, lendo a tabela `notifications` por um **usuário MySQL somente leitura** que só enxerga `notifications` e `reservations` (a tabela `notifications` não tem e-mail nem CPF; `users` fica de fora). Container, fonte de dados, dashboard e alertas ficam **como código** em `.docker/grafana/` (provisioning e dashboards); o dashboard não é editável pela tela. Um serviço `grafana-db` cria o usuário somente leitura a cada `up`, depois das migrations.

**Dashboard "Notificações":**

- **Provedor** (painel principal): **FORA DO AR** se há notificação com `last_error` começando em `circuito aberto` e `last_error_at` nos últimos 3 min; **DEGRADADO** se há erros isolados recentes; senão **OK**.
- Pendentes, enviadas, `failed`, `skipped`, a **idade da pendente mais antiga** (desde a criação) e o **atraso da pendente vencida** (há quanto tempo a mais atrasada passou do horário de envio; cresce se o worker ou a fila pararem).
- Criadas, enviadas e `failed` por minuto.
- Tempo até a entrega (média e máximo): revela uma queda que já passou.
- Erros por tipo ao longo do tempo (tempo limite, conexão, HTTP 5xx, circuito aberto).
- Notificações por estado (rosca) e a tabela das que falharam ou estão atrasadas, sem destinatário.

**Alertas** (provisionados; aviso por e-mail para o Mailpit):

| Alerta | Condição |
|---|---|
| Provedor fora do ar | `circuito aberto` por mais de 1 min |
| Notificação atrasada | pendente que passou mais de 10 min do horário de envio (worker ou fila parados) |
| Notificação com falha | qualquer `failed` nos últimos 15 min |

## 9. Casos de teste esperados (Pest, MySQL, `Http::fake`)

- **Registro (outbox):** confirmar cria uma notificação `pending` na mesma transação dos ingressos; a confirmação repetida não cria outra (`UNIQUE`); se a confirmação falha, nenhuma notificação é criada; se o despacho do job falha (fila fora), a confirmação continua 200 e a notificação fica `pending`; se a notificação não pode ser gravada, tudo é desfeito.
- **Envio:** 2xx marca `sent` com `sent_at`; o payload tem destinatário, tipo, dados do evento e **todos** os ingressos da reserva, e **não** contém o CPF nem o nome; o `Idempotency-Key` é o uuid; o provedor é chamado pelo nome do serviço.
- **Erros que repetem:** 500, 503 sem `Retry-After`, tempo limite e falha de conexão aumentam `attempts` e agendam a próxima tentativa na espera certa (lista de espera percorrida); 429 repete.
- **Erro permanente:** 422 vira `failed` sem repetir e não conta para o circuito.
- **Esgotou as tentativas:** na 6ª falha vira `failed`, com o último erro e `failed_at`, e a compra e os ingressos continuam válidos.
- **Dois jobs da mesma notificação** só fazem uma chamada (reivindicação); notificação fora do prazo, já enviada ou `failed` não é enviada.
- **Circuit breaker:** 503 com `Retry-After` abre na hora (com teto); 5 falhas seguidas abrem; um sucesso zera a contagem; com o circuito aberto o job **não** chama o provedor e se reagenda **sem** gastar tentativa; depois do tempo, **uma** chamada de prova passa, com sucesso fecha e com falha reabre; a falha que abre o circuito não gasta tentativa.
- **Histórico do erro:** o erro permanece depois de um sucesso; falha de queda ganha o prefixo `circuito aberto` e falha isolada não; a espera renova `last_error_at` e mantém o motivo; `skipped` não grava `last_error_at`; o reenvio zera o histórico.
- **Varredura:** redespacha `pending` atrasadas, ignora as futuras, as dentro da folga, as reivindicadas, as recém-despachadas e as `sent`, `failed` e `skipped`; redespacha em mais de um lote; para sem erro se a fila está fora; não repete na varredura seguinte; está agendada a cada minuto.
- **Removido ou cancelado:** vira `skipped` e não chama o provedor.
- **Reenvio:** volta `failed` a `pending` com tentativas zeradas e despacha; recusa o que não está `failed`; com a fila fora, fica `pending`; o comando reenvia todas ou uma com `--id`.
- **Provedor:** aceita a lista `data.tickets`, renderiza todos no e-mail e rejeita `ticket_issued` sem ingressos.
- **Grafana (manual, na prova real; feita e aprovada):** cada consulta do dashboard responde pela API do Grafana; com `make provider-down` e algumas compras, o painel vira FORA DO AR e o alerta dispara; com `make provider-up`, volta a OK e as notificações são enviadas.

## 10. Limitações conhecidas

- **E-mail duplicado é possível:** o provedor duplica por conta própria (20% das chamadas) e um tempo limite pode repetir um envio que ele já fez. Todas as cópias trazem os mesmos ingressos.
- O circuito vive no Redis: com o Redis fora, nada é enviado até ele voltar (a compra não é afetada).
- O estado `sent` significa "o provedor respondeu 2xx", não "o comprador leu o e-mail".
- Sem notificação de cancelamento (o enunciado não pede).
- Com um provedor **permanentemente** quebrado, as notificações ficam `pending` (a queda não gasta tentativa) em vez de `failed`. Isso aparece no Grafana (circuito aberto e idade da pendente crescendo).
- O Grafana vê **o último erro** de cada notificação, não cada tentativa: os gráficos de erro são aproximações (uma notificação com 3 falhas conta uma vez). Para saber se o provedor está fora isso basta; um histórico exato de chamadas exigiria uma tabela de eventos.
- Os painéis dependem do esquema de `notifications`.

## 11. Decisões já confirmadas

1. Outbox + job + varredura, com tabela idempotente de notificações.
2. Um e-mail por reserva confirmada, com todos os ingressos, e o provedor aceita a lista.
3. Tempo limite curto na chamada (o provedor é síncrono de propósito, para testar o tempo limite).
4. Circuit breaker e estado `failed` visível.
5. Sem painel de administração por API: observabilidade pelo **Grafana** sobre a tabela `notifications`, sem tabela de eventos.
6. A queda do provedor não gasta tentativa; `last_error` é histórico.
7. A compra nunca depende do provedor.
