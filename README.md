# Atlas: venda de ingressos com assentos numerados

API Laravel para venda relâmpago (flash sale) de ingressos com assentos numerados, mais um segundo serviço que simula um provedor de notificação instável de propósito. Tudo sobe com Docker Compose.

O foco é o comportamento sob concorrência e falha: nunca vender o mesmo assento duas vezes, notificar o comprador de forma confiável e idempotente, não travar quando o provedor cai e tratar o CPF conforme a LGPD.

| Documento | O que tem |
|---|---|
| Este README | Como rodar, endpoints, teste de carga, cenário do provedor fora do ar |
| [DECISIONS.md](DECISIONS.md) | As quatro perguntas do enunciado, respondidas |
| [ADR 0001 (PDF)](docs/adr/0001-disputa-por-assento.pdf) | Decisão arquitetural da Fase 4: como impedir a venda dupla de um assento ([fonte em Markdown](docs/adr/0001-disputa-por-assento.md)) |
| [docs/specs/](docs/specs) | Uma spec por contexto (regras, modelo de dados, limitações) |

## Sumário

1. [Como rodar do zero](#como-rodar-do-zero)
2. [Serviços e endereços](#serviços-e-endereços)
3. [Configuração (variáveis de ambiente)](#configuração-variáveis-de-ambiente)
4. [Documentação da API](#documentação-da-api)
5. [Fluxo de ponta a ponta com `curl`](#fluxo-de-ponta-a-ponta-com-curl)
6. [Testes automatizados](#testes-automatizados)
7. [Teste de carga](#teste-de-carga)
8. [Provedor fora do ar (Fase 4)](#provedor-fora-do-ar-fase-4)
9. [Relatório de vendas (Fase 5)](#relatório-de-vendas-fase-5)
10. [Rotinas agendadas](#rotinas-agendadas)
11. [LGPD e CPF](#lgpd-e-cpf)

## Como rodar do zero

Só precisa de **Docker** (com Compose) e **make**. Não há PHP, Composer nem Node no host.

```bash
git clone <url-do-repositório> atlas && cd atlas
make up
```

`make up` é o comando único. Ele constrói as imagens e sobe a stack inteira. Na primeira vez, o serviço `init` instala as dependências (API e provedor), cria o `.env` a partir do `.env.example`, gera a `APP_KEY`, roda **migrations e seeds** (perfis, permissões e o administrador) e só então os demais serviços iniciam. Pode rodar de novo a qualquer momento: o `init` é idempotente.

Sem `make`, o equivalente é `docker compose --env-file .env --env-file .docker/.env up -d --build`.

Quando terminar, a API responde em `http://localhost:8000`. Confira com `make ps`.

> **Porta ocupada?** As portas ficam em `.docker/.env` (criado a partir do `.docker/.env.example` pelo `make`): `DOCKER_NGINX_PORT`, `DOCKER_MYSQL_PORT`, `DOCKER_MAILPIT_PORT` e `DOCKER_GRAFANA_PORT`. Se mudar a da API, ajuste também `APP_URL` no `.env`.

Outros comandos úteis (`make help` lista todos):

| Comando | O que faz |
|---|---|
| `make down` | Para os containers (mantém os dados) |
| `make clean` | Para e **apaga** banco e Redis |
| `make fresh` | Recria o banco do zero e popula |
| `make logs s=worker` | Acompanha os logs de um serviço |
| `make artisan c="route:list"` | Roda um comando artisan |
| `make mysql` / `make redis-cli` | Clientes dentro dos containers |

### Credenciais de desenvolvimento

| Perfil | E-mail | Senha | Como é criado |
|---|---|---|---|
| Administrador | `admin@atlas.test` | `Admin@12345` | Seed, a partir de `ADMIN_*` no `.env` |
| Organizador | (você escolhe) | | Só o admin cadastra (`POST /api/v1/organizers`) |
| Comprador | (você escolhe) | | Cadastro público (`POST /api/v1/auth/register`) |

## Serviços e endereços

| Serviço | Papel | Endereço no host | Na rede do Docker |
|---|---|---|---|
| `nginx` | Entrada da API | http://localhost:8000 | `nginx:80` |
| `app` | API Laravel (PHP-FPM 8.5) | | `app:9000` |
| `worker` | Fila Redis (envio das notificações) | | |
| `scheduler` | Rotinas agendadas | | |
| `init` | Dependências, migrations e seeds (roda e termina) | | |
| `mysql` | MySQL 8.4 | `localhost:3306` | `mysql:3306` |
| `redis` | Fila, cache e estado do circuit breaker | | `redis:6379` |
| `provider` | **Provedor de notificação simulado** (segundo projeto Laravel, em `provider/`) | **não exposto** | `http://provider:8080` |
| `mailpit` | Caixa de e-mail de desenvolvimento (recebe o que o provedor "envia") | http://localhost:8025 | `mailpit:1025` |
| `grafana` | Dashboard e alertas das notificações | http://localhost:3001 (`admin` / `admin`) | |

O provedor **não publica porta**: só a API o alcança, pelo nome do serviço (`http://provider:8080`), como exige o enunciado.

## Configuração (variáveis de ambiente)

Tudo tem um padrão que funciona em desenvolvimento, e o `.env.example` documenta cada variável. Nenhuma configuração manual é obrigatória para subir. As que você pode querer mudar:

| Variável | Padrão | Para quê |
|---|---|---|
| `RESERVATION_TTL_MINUTES` | `10` | Prazo da reserva. Vencido e sem confirmação, o assento volta a ficar livre |
| `RESERVATION_CANCELLATION_DEADLINE_DAYS` | `0` | O cliente cancela até `starts_at` menos N dias (admin, a qualquer momento) |
| `RESERVATIONS_RECONCILE_EVERY_MINUTES` | `5` | Intervalo da rotina que recalcula os indicadores |
| `PAYMENT_WEBHOOK_TOKEN` | `dev-webhook-token-change-me` | Token do webhook de confirmação de pagamento (**troque fora de dev**) |
| `DB_LOCK_WAIT_TIMEOUT` | `1` | Espera máxima por lock no MySQL, em segundos |
| `NOTIFICATION_PROVIDER_URL` | `http://provider:8080` | Endereço do provedor, pela rede interna |
| `NOTIFICATION_TIMEOUT_SECONDS` | `3` | Tempo limite total da chamada ao provedor |
| `NOTIFICATION_MAX_ATTEMPTS` | `6` | Tentativas antes de a notificação virar `failed` |
| `NOTIFICATION_BACKOFF_SECONDS` | `10,30,120,600,1800` | Espera entre as tentativas |
| `NOTIFICATION_BREAKER_THRESHOLD` | `5` | Falhas seguidas que abrem o circuito |
| `NOTIFICATION_BREAKER_COOLDOWN_SECONDS` | `60` | Quanto o circuito fica aberto antes de sondar |
| `ADMIN_EMAIL` / `ADMIN_PASSWORD` | `admin@atlas.test` / `Admin@12345` | Administrador criado pelo seed |

A instabilidade do provedor é configurada em `provider/.env`: `CHAOS_FAILURE_RATE=0.3`, `CHAOS_DUPLICATE_RATE=0.2`, `CHAOS_SLOW_RATE=0.2` e `CHAOS_ENABLED`.

## Documentação da API

Todas as rotas ficam sob `/api/v1`. Toda resposta é JSON. Os erros seguem o formato do Laravel (`message` e, na validação, `errors`), com mensagens em português.

**Documentação interativa (OpenAPI), gerada pelo Scramble a partir do código:**

- Tela com "Try it": http://localhost:8000/docs/api
- Especificação: http://localhost:8000/docs/api.json

Para testar as rotas protegidas, faça login em `POST /api/v1/auth/login` e cole o token no campo Authentication (Bearer). A documentação só fica acessível em ambiente local.

### Mapa das rotas

| Rota | Quem | O que faz |
|---|---|---|
| `POST /auth/register` | público | Cadastro do comprador (CPF opcional) |
| `POST /auth/login`, `POST /auth/logout` | público / logado | Token pessoal (Sanctum) |
| `GET /me` | logado | Dados do usuário logado |
| `POST /organizers` | admin | Cadastra organizador |
| `GET/PATCH/DELETE /organizers/{id}` | admin | Consulta, edita e remove (anonimiza) |
| `GET/PATCH/DELETE /customers/{id}` | próprio / admin | Dados do comprador (CPF sempre mascarado) |
| `GET /customers/{id}/stats` | próprio / admin | Indicadores de reservas do comprador |
| `GET/POST /events`, `GET/PATCH/DELETE /events/{id}` | todos listam; dono / admin gerenciam | Eventos. O organizador só gerencia os próprios |
| `GET/POST /events/{id}/sectors`, `PATCH/DELETE .../sectors/{id}` | dono / admin | Setores. Cadastrar um setor gera o mapa de assentos em lote |
| `GET /events/{id}/seats` | logado | Assentos com situação (`available`, `reserved`, `sold`) |
| `GET /events/{id}/stats` | dono / admin | Indicadores de reservas do evento |
| `GET /events/{id}/sales-report` | dono / admin | **Relatório de vendas** (totais, por setor e por dia; filtros `from` e `to`) |
| `POST /events/{id}/reservations` | comprador / admin | **Reserva** um ou mais assentos (tudo ou nada) |
| `GET /reservations`, `GET /reservations/{id}` | dono / admin | Minhas compras |
| `POST /reservations/{id}/cancel` | dono / admin | Cancela compra confirmada e libera os assentos |
| `POST /webhooks/reservations/{id}/confirm` | token do webhook ou admin | **Confirma o pagamento** (simulado) e emite os ingressos |
| `GET /tickets`, `GET /tickets/{id}`, `GET /tickets/{id}/qr` | dono / admin | Ingressos e o QR em SVG |

Toda listagem é **paginada** (15 por página; `per_page` até 100) e aceita filtros e busca por query string.

Códigos que importam: **201** criação, **200** leitura e atualização, **204** remoção, **401** sem login (nunca redirecionamento), **403** sem permissão, **404** recurso de outro dono (não vaza que existe), **409** assento ocupado ou estado que não permite a operação, **422** validação ou regra de negócio.

Perfis e permissões: Laravel Sanctum para autenticação e Spatie laravel-permission para os perfis `admin`, `organizer` e `customer`. Organizador e comprador só enxergam o que é seu.

## Fluxo de ponta a ponta com `curl`

Um passo a passo completo (validado contra a stack). Troque `B` se mudou a porta.

```bash
B=http://localhost:8000/api/v1
H=(-H "Accept: application/json" -H "Content-Type: application/json")
```

**1. Admin cadastra o organizador**

```bash
ADMIN=$(curl -s "${H[@]}" -X POST $B/auth/login \
  -d '{"email":"admin@atlas.test","password":"Admin@12345"}' | python3 -c "import sys,json;print(json.load(sys.stdin)['data']['token'])")

curl -s "${H[@]}" -H "Authorization: Bearer $ADMIN" -X POST $B/organizers \
  -d '{"name":"Organizador","email":"org@example.test","password":"Senha@12345","password_confirmation":"Senha@12345"}'

ORG=$(curl -s "${H[@]}" -X POST $B/auth/login \
  -d '{"email":"org@example.test","password":"Senha@12345"}' | python3 -c "import sys,json;print(json.load(sys.stdin)['data']['token'])")
```

**2. Organizador cria o evento e o mapa de assentos.** O mapa só pode ser criado **antes** de a venda abrir (depois dela, o evento e o mapa travam). Aqui a venda abre em 1 minuto.

```bash
START=$(date -u -v+2d +%Y-%m-%dT%H:%M:%SZ)   # no Linux: date -u -d '+2 days' +%Y-%m-%dT%H:%M:%SZ
OPEN=$(date -u -v+1M +%Y-%m-%dT%H:%M:%SZ)    # no Linux: date -u -d '+1 minute' +%Y-%m-%dT%H:%M:%SZ

EVENT=$(curl -s "${H[@]}" -H "Authorization: Bearer $ORG" -X POST $B/events \
  -d "{\"name\":\"Show de teste\",\"venue\":\"Teatro\",\"starts_at\":\"$START\",\"sales_open_at\":\"$OPEN\"}" \
  | python3 -c "import sys,json;print(json.load(sys.stdin)['data']['id'])")

# 2 fileiras (A, B) de 5 assentos, R$ 150,00 cada (preço em centavos)
curl -s "${H[@]}" -H "Authorization: Bearer $ORG" -X POST $B/events/$EVENT/sectors \
  -d '{"name":"Plateia","price_cents":15000,"rows":2,"seats_per_row":5}'
```

**3. Comprador se cadastra (com CPF) e lista os assentos.** Espere a venda abrir (1 minuto).

```bash
curl -s "${H[@]}" -X POST $B/auth/register \
  -d '{"name":"Comprador","email":"comprador@example.test","password":"Senha@12345","password_confirmation":"Senha@12345","cpf":"111.444.777-35"}'

BUYER=$(curl -s "${H[@]}" -X POST $B/auth/login \
  -d '{"email":"comprador@example.test","password":"Senha@12345"}' | python3 -c "import sys,json;print(json.load(sys.stdin)['data']['token'])")

curl -s "${H[@]}" -H "Authorization: Bearer $BUYER" "$B/events/$EVENT/seats?per_page=3"
```

**4. Reserva.** Use os ids da listagem. Se algum assento estiver ocupado, **nenhum** é reservado e a resposta é 409 com `seat_ids`.

```bash
RES=$(curl -s "${H[@]}" -H "Authorization: Bearer $BUYER" -X POST $B/events/$EVENT/reservations \
  -d '{"seat_ids":[<id-do-assento>]}' | python3 -c "import sys,json;print(json.load(sys.stdin)['data']['id'])")
```

**5. Confirmação.** É o webhook de pagamento simulado, com o token do `.env` (ou o login de um admin). Gera um ingresso por assento e enfileira a notificação. É idempotente: repetir devolve a mesma compra.

```bash
curl -s -H "Accept: application/json" -H "Authorization: Bearer dev-webhook-token-change-me" \
  -X POST $B/webhooks/reservations/$RES/confirm
```

**6. Ingressos, QR e e-mail.** O QR contém só o código aleatório do ingresso, nunca dado pessoal. O e-mail de confirmação aparece no Mailpit (http://localhost:8025) quando o provedor o entrega.

```bash
curl -s "${H[@]}" -H "Authorization: Bearer $BUYER" $B/tickets
curl -s -H "Authorization: Bearer $BUYER" $B/tickets/<id-do-ingresso>/qr > ingresso.svg
```

**7. Cancelamento** (compra confirmada, reserva inteira; os assentos voltam à venda na hora).

```bash
curl -s "${H[@]}" -H "Authorization: Bearer $BUYER" -X POST $B/reservations/$RES/cancel
```

## Testes automatizados

```bash
make test               # suíte inteira (Pest, em MySQL real)
make test f=NomeDoTeste # filtro
make pint               # formatação
make stan               # Larastan, nível 6
```

Os testes rodam em **MySQL real** (banco `atlas_testing`, criado automaticamente), não em SQLite: o SQLite não reproduz locks nem concorrência, que é o ponto central do projeto. Cobrem cadastro, listagem, reserva sem duplicidade, expiração, confirmação com geração única de ingresso, notificação com retry e idempotência, circuit breaker, cancelamento, LGPD e as rotinas agendadas. Cada arquivo de feature cobre sucesso, validação (422), sem login (401), sem permissão (403) e recurso de outro dono.

Como os testes de feature rodam dentro de uma transação, eles **simulam** as corridas (um intruso grava entre duas consultas, deadlock e espera de lock lançados como o MySQL os lança). A disputa **em paralelo de verdade** é verificada no teste de carga, abaixo. Depois de cada regra de concorrência ou de dinheiro, também quebrei a regra de propósito para confirmar que algum teste falha.

## Teste de carga

Comando artisan que simula compradores disputando os mesmos assentos assim que a venda abre:

```bash
make artisan c="load:reserve-seats"                                        # padrão: 60 compradores, 10 assentos
make artisan c="load:reserve-seats --buyers=200 --seats=50"                # mais carga
make artisan c="load:reserve-seats --buyers=100 --seats=20 --seats-per-order=3"  # pedidos de vários assentos
```

| Opção | Padrão | |
|---|---|---|
| `--buyers` | 60 | Compradores concorrentes (cada um com CPF e token próprios) |
| `--seats` | 10 | Assentos disputados |
| `--seats-per-order` | 1 | Assentos por pedido (sorteados, então os pedidos se sobrepõem) |
| `--url` | `http://nginx` | Endereço da API, pela rede interna do Docker |
| `--keep` | | Mantém os dados criados, para inspecionar |

O comando cria organizador, evento com a venda já aberta, setor e compradores, dispara **todas as reservas ao mesmo tempo** por HTTP (passando por nginx, PHP-FPM e MySQL, o caminho real) e **confere o banco contra as respostas**. Sai com código diferente de zero se encontrar: assento confirmado para dois compradores, mais de um item de reserva por assento, resposta diferente de 201 e 409, ou comprador cujo estado no banco não bate com a resposta. Ao final, apaga o que criou.

### Resultado (60 requisições, 10 assentos)

```
+--------------------------------+-------------------------+
| Métrica                        | Valor                   |
+--------------------------------+-------------------------+
| Requisições concorrentes       | 60                      |
| Assentos disputados            | 10                      |
| Assentos por pedido            | 1                       |
| Tempo total                    | 581 ms                  |
| Respostas 201                  | 10                      |
| Respostas 409                  | 50                      |
| Latência mín / p50 / p95 / máx | 59 / 379 / 551 / 556 ms |
| Assentos ocupados no banco     | 10 (esperado: 10)       |
+--------------------------------+-------------------------+
OK: nenhum assento foi reservado para duas pessoas, e o banco bate com as respostas.
```

10 reservas aceitas para 10 assentos, 50 recusadas com 409, nenhum assento com dois donos, nenhum erro 5xx.

Outros cenários, rodados na mesma stack:

| Cenário | 201 | 409 | Assentos ocupados | Resultado |
|---|---|---|---|---|
| 200 compradores, 50 assentos (3 rodadas) | 49 a 50 | 150 a 151 | igual ao nº de assentos distintos pedidos | OK |
| 100 compradores, 20 assentos, 3 por pedido | 6 | 94 | 18 (6 × 3) | OK (tudo ou nada) |

Com 1 assento por pedido o esperado é o número de assentos **distintos sorteados** (com 200 compradores sobre 50 assentos, às vezes um assento não é pedido por ninguém).

### O teste detecta a venda dupla?

Um teste que nunca falha não prova nada. Quebrei cada camada de proteção de propósito (200 compradores, 50 assentos) e rodei o mesmo comando:

| O que foi removido | Resultado |
|---|---|
| Lock e checagem (fica só o `UNIQUE`) | Passa: o `UNIQUE` segura sozinho |
| `UNIQUE` (ficam lock e checagem) | Passa: lock e checagem seguram sozinhos |
| **Lock, checagem e `UNIQUE`** | **Falha**: 200 respostas 201 e assentos vendidos para até 8 pessoas |

Cada camada protege sozinha, e o teste enxerga a venda dupla quando as três caem. Como a garantia funciona está em [DECISIONS.md](DECISIONS.md).

## Provedor fora do ar (Fase 4)

O provedor tem um modo "fora do ar" (maintenance mode do Laravel: responde **503 com `Retry-After`**; a rota `/up` continua 200).

```bash
make provider-down   # derruba o provedor
make provider-up     # traz de volta
```

**O que acontece enquanto ele está fora do ar:**

- **Reservar e confirmar não esperam o provedor.** A notificação é gravada na mesma transação que emite os ingressos (outbox) e enviada por um job separado, na fila. A confirmação responde na hora, com o provedor no ar ou não.
- **A API não fica chamando o provedor.** Um **circuit breaker** (estado no Redis) abre na hora ao receber o 503 e para de chamar o provedor. A cada minuto, **uma** chamada de sondagem tenta ver se ele voltou. As notificações pendentes **esperam sem gastar tentativa** (e sem ir para `failed`), e seguem sozinhas quando ele volta.
- **Ninguém fica sem notificação em silêncio.** Toda notificação tem estado (`pending`, `sent`, `failed`, `skipped`), último erro e horário, e as falhas aparecem no dashboard e nos alertas.
- **Esgotadas as tentativas** (6, com espera de 10 s, 30 s, 2 min, 10 min e 30 min), a notificação vira `failed`, visível no Grafana. A compra e os ingressos continuam válidos, e o comprador os vê em `GET /tickets`. O reenvio é manual: `make artisan c="notifications:retry-failed"` (ou `--id=<n>`).
- **Duplicidade é possível** (o provedor duplica de propósito e um tempo limite pode ocorrer depois de ele já ter enviado). Toda cópia do e-mail traz **os mesmos códigos de ingresso**.

### Como perceber que a comunicação está com problema

Abra o **Grafana** em http://localhost:3001 (usuário e senha `admin` / `admin`, só de desenvolvimento), dashboard **Notificações**. Ele mostra o estado do provedor (**NO AR**, **DEGRADADO** ou **FORA DO AR**), notificações pendentes, enviadas e com falha, a idade da pendente mais antiga e os erros por tipo. O Grafana lê o MySQL com um usuário **somente leitura**, que só enxerga as tabelas `notifications` e `reservations`.

Três alertas, como código (`.docker/grafana/provisioning/alerting`), com aviso por e-mail para o Mailpit (http://localhost:8025):

| Alerta | Dispara quando |
|---|---|
| Provedor de notificação fora do ar | O circuito está aberto há mais de 1 minuto |
| Notificação atrasada | Uma pendente passou 10 minutos do horário e nada a despachou (worker ou fila parados) |
| Notificação com falha | Alguma notificação virou `failed` nos últimos 15 minutos |

### Roteiro para reproduzir

1. `make up` e crie o evento e as reservas pelo fluxo com `curl` acima (deixe 3 ou 4 reservas pendentes, com os ids guardados).
2. `make provider-down`.
3. Confirme compras (webhook): a resposta continua rápida. Veja o painel ir para **FORA DO AR** e, em ~1 a 2 minutos, o e-mail `[FIRING]` no Mailpit.
4. `make provider-up`. Em cerca de 1 minuto o circuito fecha, as notificações pendentes saem e o e-mail `[RESOLVED]` chega.

### Prova real (resumo)

Rodei esse cenário com 22 compras confirmadas (10 com o provedor no ar e 12 com ele fora do ar) e o provedor com a instabilidade padrão:

- **Confirmação:** 34 a 133 ms com o provedor no ar e **37 a 87 ms com ele fora do ar**. A queda não afetou as compras.
- **Chamadas ao provedor durante a queda:** 1 para abrir o circuito e depois 1 sondagem por minuto, para 13 notificações pendentes.
- **Notificações que esperaram o circuito:** ficaram com 0 tentativas gastas e nenhuma virou `failed`.
- **Alertas:** o de queda disparou em ~97 s e o e-mail `[RESOLVED]` chegou depois do `make provider-up`.
- **Resultado:** 22 compras, 44 ingressos, 44 códigos únicos. Os e-mails recebidos tinham os mesmos códigos dos ingressos, **nenhum com CPF**, e algumas cópias repetidas (duplicidade do provedor e tempos limite), como esperado.

## Relatório de vendas (Fase 5)

`GET /api/v1/events/{id}/sales-report` (organizador dono e admin) devolve o que o evento **vendeu**: totais (ingressos, receita em centavos, ticket médio, ocupação e compras canceladas), uma linha por setor e a série por dia (UTC). Filtros opcionais `from` e `to` (`AAAA-MM-DD`, até 366 dias). Venda é reserva confirmada e não cancelada; pendente, vencida e cancelada não contam. Detalhes e decisões em [docs/specs/relatorio-de-vendas.md](docs/specs/relatorio-de-vendas.md).

**Desempenho com ~200 mil ingressos.** O seed cria um evento com 200 mil ingressos em ~106 mil reservas:

```bash
make seed-sales            # ~200 mil ingressos (leva alguns minutos); make seed-sales n=50000 para menos
```

| Como o relatório é calculado | Tempo (200 mil ingressos) |
|---|---|
| Agregando reservas e itens na hora | **5 a 7 s** (só a consulta por setor leva ~4 s) |
| Mesma agregação com um índice cobrindo `reservations` | ainda ~4,5 s (o índice só ajuda a consulta por dia: 0,8 s para 0,4 s) |
| **Lendo o resumo mantido pela conciliação** | **10 a 150 ms** de cálculo (a primeira chamada inclui o aquecimento do PHP). Pela API, de ponta a ponta com `curl` no host, 0,2 a 0,5 s, quase tudo de autenticação e rede do Docker |

O índice não resolve porque o custo está em juntar 200 mil linhas a cada requisição. Por isso a conciliação (`reservations:reconcile`, a cada 5 minutos) mantém um resumo por evento, dia e setor, recalculando **só os dias que mudaram**, e o relatório apenas o lê. O preço é um atraso de até 5 minutos, informado em `calculated_at`. Conferi o resumo contra a agregação ao vivo, número a número (ingressos, receita e cancelamentos) e eles batem.

Para reconstruir o resumo de um evento já existente (ou reparar uma divergência): `make artisan c="sales:rebuild --event=<id>"`. Reconstruir os 200 mil ingressos leva ~8 s.

## Rotinas agendadas

O serviço `scheduler` roda `schedule:run` a cada minuto:

| Rotina | Frequência | O que faz |
|---|---|---|
| `reservations:reconcile` | a cada 5 min (configurável) | Apaga os itens de reservas vencidas, recalcula os indicadores e atualiza o resumo do relatório de vendas (só os dias alterados). Uma execução por vez |
| `notifications:dispatch-pending` | a cada minuto | Varredura: despacha notificações pendentes que ficaram sem job |
| `tickets:purge-past-events` | diária, 03:00 | Apaga os ingressos (e a cópia do CPF) de eventos que já aconteceram |

**Nenhuma delas participa da correção do que o cliente vê:** a disponibilidade de um assento é decidida pela data de expiração na hora da consulta, então um assento vencido volta a ficar livre no instante em que o prazo passa, mesmo que nenhuma rotina tenha rodado.

## LGPD e CPF

- O CPF é **opcional no cadastro**, mas **a reserva exige CPF** (sem ele, 422 pedindo que o comprador atualize o cadastro).
- Fica **criptografado** no banco, com um **hash** (HMAC) para unicidade e busca sem expor o valor. Nas respostas da API só aparece **mascarado** (`***.444.777-**`). Nunca vai para logs nem para o payload enviado ao provedor.
- O ingresso guarda uma **cópia própria** do CPF, para conferência na entrada, e continua válido mesmo que o comprador seja removido. A cópia é apagada por rotina depois da data do evento.
- **Remover pessoa é anonimizar** (soft delete): nome, e-mail e CPF deixam de identificar o usuário. Organizador com evento em aberto não pode ser removido.
