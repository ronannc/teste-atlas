# DECISIONS

## 1. Como garanti que o mesmo assento não é vendido duas vezes, e o que me faria confiar nisso em produção

A garantia final está no banco: `reservation_items` tem `UNIQUE(seat_id)`, então nunca existem duas reservas para o mesmo assento. Antes de chegar nele, o `StoreReservationService` tem mais duas camadas. A primeira é um lock `FOR UPDATE` nas linhas de `seats` pedidas, sempre em ordem crescente de id, para evitar deadlock entre pedidos que se cruzam. A segunda remove o item de reservas já vencidas e confere o que sobrou. Se sobrou algo, responde 409.

Confio em produção pelo teste de carga feito: 60 compradores disputando 10 assentos deram 10 respostas 201 e 50 respostas 409, sem nenhum assento duplicado. E ainda pela garantia da chave UNIQUE em `reservation_items` que impede de reservar o mesmo assento duas vezes.

## 2. Como tratei a instabilidade do provedor (falha, demora, duplicidade) e por quê

A compra nunca depende do provedor. A notificação é uma linha em `notifications` gravada na mesma transação que emite os ingressos. O envio roda depois, num job de fila separado. Provedor lento ou fora do ar não segura a reserva nem a confirmação.

- **Demora:** A chamada tem timeout de 3 s, então o worker não fica preso.
- **Falha:** timeout, erro de conexão, 5xx e 429 repetem com espera crescente, até 6 tentativas. Um 4xx permanente vira `failed` na hora.
- **Duplicidade:** Garanto que toda cópia do e-mail traz os mesmos códigos de ingresso, então o comprador nunca fica confuso. Também mando um `Idempotency-Key` para correlação.
- **Visibilidade:** Toda notificação tem estado (`pending`, `sent`, `failed`, `skipped`), tentativas e último erro. Se esgotar as tentativas, aparece no dashboard do Grafana e dispara um alerta por e-mail. O reenvio é o comando `notifications:retry-failed`.

Escolhi o outbox porque chamar o provedor dentro da transação da compra seguraria locks de assento, e um job sem registro no banco pode perder a notificação sem ninguém ver.

## 3. O que acontece quando o provedor fica indisponível por mais tempo, e por quê

Um circuit breaker abre na hora com um 503, ou depois de 5 falhas seguidas. Com ele aberto, nenhum evento chama o provedor. As notificações se reagendam sem gastar tentativa e sem virar `failed`. A cada minuto, uma única chamada de sondagem testa se o provedor voltou. Se voltou, o circuito fecha e as pendentes seguem sozinhas.

Reagi assim porque tentar de novo a cada notificação, sabendo que o serviço está fora, gasta worker e chamadas à toa, e esse custo cresce rápido quando muitas compras são confirmadas. Assim as compras não travam, a API não martela um serviço morto e uma queda longa não perde notificação. O limite que aceito é o e-mail chegar atrasado, enquanto o ingresso já está disponível na API. Como cada notificação tem estado e o Grafana alerta, a equipe percebe e age rápido.

## 4. Uso de IA

Todo o código foi gerado por IA (Claude Code), em pair programming. Eu defini as decisões de arquitetura e de regra de negócio. Para cada etapa, escrevíamos uma spec que eu aprovava antes da implementação. Sei explicar cada decisão e alterá-la ao vivo.

Decisões minhas:

- **Expiração pela data**, sem rotina agendada na correção. A rotina só faz limpeza e conciliação.
- **Compra confirmada desacoplada do cliente:** o cliente pode ser removido e o ingresso continua válido, até ser apagado depois do evento.
- **Semáforo Redis como camada extra.** Propus e as medições mostraram que lock mais `UNIQUE` bastam, então ficou fora e consta no ADR como evolução.

Walkthrough das três peças críticas:

- **Reserva:** trava os assentos em ordem de id, limpa os itens vencidos, confere o que sobrou e insere os itens. Qualquer erro desfaz tudo.
- **Confirmação:** trava a reserva, confere o prazo depois do lock e, numa transação, emite um ingresso por assento e grava a notificação. É idempotente.
- **Envio:** reivindica a notificação com um `UPDATE` atômico, consulta o circuito, chama o provedor e classifica a resposta.

Verifiquei o código gerado com testes em MySQL real, teste de carga, mutações e uma prova real com o provedor derrubado.
