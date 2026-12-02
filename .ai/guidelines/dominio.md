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

