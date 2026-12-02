# DECISIONS

Respostas diretas às quatro perguntas do enunciado. A decisão arquitetural aprofundada (alternativas descartadas, escala, sugestão de regra de produto) está no [ADR em PDF](docs/adr/0001-disputa-por-assento.pdf); aqui fica o que foi feito e por quê. Os detalhes de cada regra estão nas specs em [docs/specs](docs/specs).

## 1. Como garanti que o mesmo assento não é vendido duas vezes, e o que me faria confiar nisso em produção

**Não existe coluna de estado no assento.** Um assento está ocupado quando existe uma linha dele em `reservation_items`, e essa tabela tem `UNIQUE(seat_id)`. A garantia vive no banco, então vale para qualquer número de instâncias da aplicação, e não em memória ou em Redis.

Em cima disso, três camadas no `StoreReservationService`, nesta ordem:

1. **Lock `SELECT ... FOR UPDATE` nas linhas de `seats` pedidas, sempre em ordem crescente de id.** Quem pede o mesmo assento espera a transação do outro. A ordem fixa evita que dois pedidos com assentos em comum travem em ordem trocada e se matem em deadlock.
2. **Com o lock, uma leitura comum confere se sobrou algum item para esses assentos.** Se sobrou, 409. Antes disso, o item de uma reserva **vencida** é removido (por chave primária), porque a reserva vencida não segura mais o assento.
3. **`UNIQUE(seat_id)` como rede final.** Se alguma coisa escapou das duas primeiras, o `INSERT` falha e a violação vira 409.

Dois detalhes que não são óbvios e que eu medi em vez de assumir:

- **A checagem do passo 2 é uma leitura comum, de propósito.** Uma leitura travante (ou um `DELETE ... WHERE seat_id IN (...)`) sobre uma chave única que **não existe** trava o intervalo (gap lock) do índice no REPEATABLE READ. Como quase todo assento pedido está livre, dois pedidos de assentos livres diferentes ficavam esperando o gap um do outro e davam deadlock. Está comentado no código para ninguém "otimizar" isso.
- **Deadlock, espera de lock esgotada e violação do `UNIQUE` respondem 409, nunca 500.** A transação tenta até 3 vezes antes de desistir, e a espera por lock é curta (`DB_LOCK_WAIT_TIMEOUT`, 1 s), para o pedido não ficar pendurado.

**A expiração não depende de nenhuma rotina.** A situação do assento é decidida pela data, na hora da consulta (`Seat::statusExpression()`): uma reserva vencida e não confirmada libera o assento no instante em que `expires_at` passa. A rotina `reservations:reconcile` só limpa o lixo e recalcula indicadores; se ela parar, ninguém vê assento errado. A confirmação trava a linha da reserva e confere o prazo **depois** do lock, e quem libera um item vencido reavalia a condição dentro do próprio `DELETE`, então nunca apaga o assento de uma compra que acabou de ser confirmada.

**O que me faria confiar em produção:**

- **O teste de carga** (`php artisan load:reserve-seats`): 60 compradores disputando 10 assentos pela rede, passando por nginx, PHP-FPM e MySQL, dão 10 respostas 201 e 50 respostas 409. O comando confere o banco contra as respostas e falha se houver assento com dois donos. Rodei também 200 por 50 e pedidos de 3 assentos que se sobrepõem, sem nenhum 5xx.
- **Mutações.** Quebrei cada camada de propósito: sem lock e sem checagem o `UNIQUE` segura sozinho; sem `UNIQUE` o lock e a checagem seguram sozinhos; sem as três o teste falha, com assentos vendidos para até 8 pessoas. Ou seja, o teste enxerga o problema, e cada camada protege de verdade, não só no papel.
- **O banco como árbitro final.** Mesmo que eu erre uma regra na aplicação, o `UNIQUE` impede a venda dupla.

**O que eu ainda monitoraria em produção** (e que o teste de carga não cobre): a taxa de 409 com a mensagem "estão sendo disputados agora" (indica espera de lock esgotada, ou seja, venda perdida por contenção, não por assento ocupado) e a latência p95 da reserva. Em 200 compradores sobre 50 assentos a latência chegou a cerca de 2 s no p95 porque as transações se enfileiram no lock; é esse número que cresce com a carga. O limite real desta abordagem (um MySQL primário e linhas de assentos quentes) e o que mudar primeiro com 10x ou 100x estão no ADR.

## 2. Como tratei a instabilidade do provedor (falha, demora, duplicidade) e por que essa abordagem

**A compra nunca depende do provedor.** A notificação é uma linha na tabela `notifications` criada **na mesma transação** que emite os ingressos (padrão outbox). Ou a compra confirmada e a notificação existem juntas, ou nenhuma existe. Depois do commit, a confirmação despacha um job numa fila separada. Se o despacho falhar (Redis fora, por exemplo), a confirmação continua 200 e a notificação fica `pending`, e uma varredura a cada minuto a despacha depois. Por isso nenhuma compra confirmada fica sem notificação por causa de falha da fila.

**Cada tipo de problema é tratado de um jeito** (`SendNotificationService`):

- **Demora:** tempo limite total de 3 s na chamada. O provedor normal leva até ~0,8 s e os picos levam de 5 a 12 s, então 3 s separa bem os dois casos e prende o worker por pouco tempo.
- **Falha:** tempo limite, falha de conexão, 5xx e 429 repetem, com espera crescente (10 s, 30 s, 2 min, 10 min, 30 min), até 6 tentativas. Erro 4xx permanente (payload recusado) vira `failed` na hora, porque repetir não adianta.
- **Duplicidade:** não existe entrega exatamente uma vez com um provedor que não deduplica. Um tempo limite pode acontecer **depois** de ele já ter enviado, e a repetição gera outro e-mail; ele também duplica por conta própria. Em vez de fingir que resolvo isso, garanto o que importa: **toda cópia do e-mail traz os mesmos códigos de ingresso**, então o comprador nunca fica com ingressos diferentes. Mando um `Idempotency-Key` (o uuid da notificação) para correlação nos logs do provedor. Verifiquei na prova real: todas as cópias recebidas tinham os códigos do banco.
- **Dois jobs ao mesmo tempo para a mesma notificação:** o job "reivindica" a linha com um `UPDATE` atômico por chave primária (`locked_until`); quem não vence, sai. Isso impede enviar a mesma notificação em paralelo.

**O comprador nunca fica sem notificação em silêncio.** Toda notificação tem estado (`pending`, `sent`, `failed`, `skipped`), número de tentativas, último erro e horário. `sent` só é gravado com um 2xx. Se esgotar as tentativas, vira `failed`, aparece no Grafana e dispara um alerta; a compra e os ingressos continuam válidos e o reenvio é um comando (`notifications:retry-failed`). O log de cada falha não leva dado pessoal (e-mail mascarado, nunca o CPF).

**Por que essa abordagem:** o outbox troca "chamar o provedor na confirmação" por "registrar a intenção junto com a compra", que é o jeito de não perder notificação e de não depender de um serviço instável para vender. Descartei chamar o provedor dentro da transação da compra (o provedor lento seguraria locks de assento) e descartei só colocar um job na fila sem registro no banco (se a fila perde o job, o comprador fica sem aviso e ninguém vê).

## 3. O que acontece quando o provedor fica indisponível por um período mais longo, e por que reagi assim

Um **circuit breaker** (`NotificationCircuitBreaker`, estado no Redis, compartilhado por todos os workers):

- **Abre na hora** quando o provedor responde 503 com `Retry-After` (o modo "fora do ar"), ou depois de **5 falhas seguidas** de tempo limite, conexão ou 5xx. Um sucesso zera a contagem.
- **Aberto, ninguém chama o provedor.** As notificações pendentes **se reagendam para depois do prazo do circuito, sem gastar tentativa**, e sem ir para `failed`.
- **A cada minuto, uma única chamada de sondagem** (garantida por um lock) tenta ver se ele voltou. Se der certo, o circuito fecha e as notificações seguem sozinhas. Se não, reabre.

**Por que reagir assim:**

- **Compras não travam**, porque já não dependem do provedor (resposta 2: outbox). Na prova real, a confirmação levou de 37 a 87 ms com o provedor fora do ar.
- **A API não fica chamando um serviço morto.** Sem o circuito, cada notificação gastaria uma chamada (e até 3 s de worker) por tentativa. Na prova real o provedor recebeu apenas **uma chamada para abrir o circuito e depois uma sondagem por minuto**, para 13 notificações pendentes.
- **Uma queda longa não vira perda.** Quem esperou o circuito não gasta tentativa: as 12 notificações da queda terminaram com 0 tentativas gastas e nenhuma virou `failed`. Só falha isolada (provedor no ar, mas respondendo mal) gasta tentativa.
- **Dá para perceber o problema.** O dashboard do Grafana mostra o provedor como **FORA DO AR**, e o alerta "Provedor de notificação fora do ar" dispara depois de 1 minuto de circuito aberto, com e-mail para o Mailpit (na prova real, em ~97 s; o aviso de resolvido chegou depois do `make provider-up`). Escolhi o Grafana, lendo o banco com um usuário **somente leitura**, em vez de um painel administrativo, porque o projeto não tem front-end e as notificações já guardam todo o estado necessário.

**Limite que aceito:** com o circuito aberto por muito tempo, as notificações ficam `pending` e o comprador recebe o e-mail só quando o provedor volta (o ingresso está disponível na API desde a compra). Limitei a abertura a 300 s por ciclo (`NOTIFICATION_BREAKER_MAX_OPEN_SECONDS`) para que a recuperação seja detectada em minutos, não em horas, mesmo que o `Retry-After` do provedor seja enorme.

## 4. Uso de IA: o que foi e a lógica explicada como em um code review

**Usei IA (Claude Code) em praticamente todo o código.** O trabalho foi em pair programming: **as decisões de arquitetura e de regra de negócio foram minhas** e a IA escreveu e testou o código depois da minha aprovação de cada etapa (primeiro uma spec em `docs/specs/`, que eu aprovava, depois a implementação). Não estou dizendo que escrevi cada linha: estou dizendo que consigo explicar cada decisão e alterar ao vivo.

**Decisões que foram minhas, e algumas em que corrigi a proposta da IA:**

- **Disponibilidade decidida pela data, sem coluna de estado nem rotina na correção.** A ideia inicial combinava checagem pela data com um job de expiração; questionei se o job era necessário, e a rotina ficou só como limpeza e indicadores.
- **Compra confirmada nunca é tocada pela remoção do cliente**, e o ingresso mantém cópia própria do CPF e continua válido. A proposta inicial liberava o assento; apontei que ingresso válido não pode perder o assento.
- **QR com um código aleatório, nunca com CPF.** O CPF fica só no banco, criptografado.
- **Confirmação como webhook com token**, e não como endpoint do cliente, para parecer pagamento de verdade.
- **Os indicadores só são escritos pela rotina de conciliação**, para os contadores não virarem ponto de disputa de lock na reserva.
- **Perguntas de code review que fiz e que mudaram o código:** por que ler antes de apagar em vez de um `DELETE` direto (a resposta é o gap lock da seção 1, que medimos); um parâmetro `Lock $lock` recebido e nunca usado (removido); um laço manual de lotes (trocado por `chunkById`); `DB::statement('SET SESSION ...')` a cada chamada (movido para o init command da conexão, executado uma vez); painel administrativo de notificações (descartado por exigir front, trocado por Grafana).
- **O semáforo Redis por assento ficou de fora**: o teste de carga mostrou que lock mais `UNIQUE` bastam, e ele só traria uma peça a mais para defender. Fica no ADR como evolução para 10x e 100x.

**Walkthrough das três peças mais críticas, como em um code review:**

1. **`StoreReservationService::reserve`** (reserva): trava as linhas de `seats` em ordem de id (`lockForUpdate`), remove por chave primária os itens vencidos dos assentos pedidos, lê com `SELECT` comum o que sobrou e, se algo sobrou, lança 409. Se nada sobrou, cria o cabeçalho da reserva (com o preço de cada assento copiado e `expires_at`) e insere um item por assento. O `UNIQUE(seat_id)` é a rede final. Tudo ou nada: qualquer exceção desfaz a transação inteira. A parte sutil é que a checagem é uma leitura sem lock, por causa do gap lock; mudar isso para um `DELETE ... WHERE seat_id IN` reintroduz o deadlock.

2. **`ConfirmReservationService`** (confirmação): trava a **linha da reserva**, toma o instante **depois** do lock (quem esperou outra transação não confirma com relógio velho), recusa se cancelada, vencida ou se faltar item, e então, numa única transação, grava `confirmed_at`, cria um ingresso por assento (código de 128 bits, preço copiado, cópia criptografada do CPF) e a linha de notificação. É idempotente: repetir devolve a mesma compra, e `UNIQUE(reservation_id, seat_id)` impede ingresso duplicado mesmo se a regra falhar.

3. **`SendNotificationService` e `NotificationCircuitBreaker`** (envio): o job reivindica a notificação com um `UPDATE` atômico; pergunta ao circuito se pode chamar o provedor (se não, reagenda sem gastar tentativa); chama com tempo limite curto; classifica a resposta (2xx envia; tempo limite, conexão, 5xx e 429 repetem; outro 4xx falha na hora). Uma falha que abre o circuito é parte de uma queda e não gasta tentativa; uma falha isolada gasta e entra no backoff. O circuito fecha quando uma única chamada de sondagem tem sucesso.

**Como verifiquei o que a IA gerou**, para não depender só de ler: suíte de testes em MySQL real (inclusive simulando corridas e deadlock), o teste de carga com a conferência do banco, as mutações (quebrar a regra de propósito e confirmar que algum teste falha; já peguei testes que não testavam nada assim e os reforcei), Larastan nível 6 e Pint, e a prova real com o provedor derrubado, conferindo no banco, no Mailpit e no Grafana.

## Extra (Fase 5): relatório de vendas com ~200 mil ingressos

Escolhi um item da Fase 5 e o fiz com medição, em vez de vários pela metade.

- **O que fiz:** `GET /events/{id}/sales-report` (dono e admin) com totais, por setor e por dia. A fonte são as reservas confirmadas e seus itens, e não os ingressos, porque a rotina de retenção apaga os ingressos depois do evento e o relatório de um evento passado precisa continuar existindo.
- **O que medi antes de decidir:** agregando na hora, com 200 mil ingressos, o relatório levou **5 a 7 s**. Tentei o índice óbvio (cobrindo `reservations`): a consulta por dia caiu de ~0,8 s para ~0,4 s, mas a por setor, que é a lenta (~4 s), não mudou, porque o custo está em juntar 200 mil linhas, não em achar linhas.
- **O que escolhi:** o relatório lê um **resumo por evento, dia e setor, escrito pela conciliação** (a mesma rotina que já mantém os indicadores), recalculando só os dias que mudaram. Resposta em **10 a 150 ms**. O preço é um atraso de até 5 minutos, que o JSON informa em `calculated_at`. Não escrevi o resumo na hora da confirmação para não criar uma linha quente que todos os compradores disputariam, o mesmo motivo de os indicadores serem escritos só pela rotina.
- **Como garanti que o resumo está certo:** os testes comparam o relatório com a agregação ao vivo, cobrem o dia reaberto por cancelamento (uma compra cancelada hoje altera o dia em que foi confirmada) e provam que só os dias alterados são recalculados. Quebrei 10 regras de propósito e 8 testes falharam; as 2 que sobreviveram são mutações equivalentes (a regra já é garantida por outro filtro ou pelo cancelamento apagar os itens). Também conferi o resumo do evento de 200 mil contra a agregação ao vivo, número a número.
- **O que fica de fora:** quebra por comprador ou por hora, exportação e o fuso do organizador (os dias são UTC; mudar isso é regra de produto).

