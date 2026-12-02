# ADR 0001: Como impedir que o mesmo assento seja vendido duas vezes

**Status:** aceita e implementada · **Escopo:** reserva de assento (`StoreReservationService`) · **Base:** MySQL 8.4 (InnoDB, REPEATABLE READ)

## Contexto

Na venda relâmpago, muita gente pede os mesmos assentos no mesmo segundo. O sistema roda com várias instâncias da API, a reserva é temporária (expira em 10 min) e o pedido pode ter vários assentos, que valem **todos ou nenhum**. A garantia de que um assento nunca tem dois donos precisa valer **no banco**, e não na memória de um processo. Tão importante quanto não vender em dobro: recusar rápido e de forma previsível (409, nunca 500) quem perdeu a disputa.

## Decisão

Três camadas, nesta ordem, dentro de uma transação:

1. **Lock pessimista por assento:** `SELECT ... FOR UPDATE` nas linhas de `seats` pedidas, **sempre em ordem crescente de id** (a ordem fixa impede deadlock entre pedidos com assentos em comum). Nenhum lock de setor ou de evento.
2. **Conferência com leitura comum:** com o lock, remove-se (por chave primária) o item de reserva vencida e confere-se, com um `SELECT` sem lock, se sobrou algum item para os assentos. Se sobrou, 409.
3. **`UNIQUE(seat_id)` em `reservation_items` como rede final.** O assento não tem coluna de estado: está ocupado se existe um item dele, e a expiração é decidida pela data (`expires_at`) na hora da consulta. Nenhuma rotina participa da correção.

Deadlock, espera de lock esgotada (1 s) e violação do `UNIQUE` viram **409**; a transação tenta até 3 vezes antes de desistir.

## Alternativas consideradas e descartadas

| Alternativa | Por que não |
|---|---|
| **Só o `UNIQUE`** (inserir e tratar a violação) | Correta, mas incompleta: não resolve a reserva **vencida**, que precisa ser removida antes de inserir de novo, e dois pedidos do mesmo assento vencido disputariam a remoção. Fica como rede final, não como mecanismo principal. |
| **Lock otimista** (coluna de estado/versão em `seats`, `UPDATE ... WHERE version = ?`) | Exige estado materializado no assento, e a expiração passaria a ter de **escrever** nele: a rotina viraria parte da correção. Para vários assentos, vira um `UPDATE` com contagem de linhas e retry na aplicação. Mais peças para o mesmo efeito. |
| **Semáforo ou lock distribuído no Redis** (`SET NX` por assento) | Rápido e recusa cedo, mas é uma **segunda fonte da verdade**: se o Redis cai, perde a chave ou o TTL vence antes da transação, o assento é vendido em dobro. Só serve se o banco continuar sendo o árbitro, e então vira otimização, não garantia. |
| **Fila serial** (um consumidor por evento) | Elimina a disputa, mas cria gargalo e ponto único de falha por evento, e tira a resposta síncrona (201 ou 409 na hora). |
| **`SERIALIZABLE` ou lock de setor/tabela** | Correto, porém serializa todo mundo que compra no mesmo setor, mesmo em assentos diferentes. O lock por assento é a menor granularidade possível. |
| **`DELETE ... WHERE seat_id IN (...)` para liberar o vencido** | Medido: uma operação travante por chave única que **não existe** trava o intervalo (gap lock) do índice. Dois pedidos de assentos livres diferentes ficavam esperando o gap um do outro e davam deadlock. Por isso a conferência é um `SELECT` comum e o `DELETE` é por chave primária. |

## Consequências e trade-offs

- **Evidência:** 60 compradores disputando 10 assentos pela rede (nginx, PHP-FPM, MySQL) dão 10 respostas 201 e 50 respostas 409, sem assento duplicado. Quebrando as três camadas de propósito, o teste de carga detecta a venda dupla (até 8 donos no mesmo assento); só com o `UNIQUE`, ou só com o lock e a conferência, não há venda dupla.
- **O que se sacrifica:** vazão em assentos "quentes". As transações se enfileiram no lock: com 200 compradores sobre 50 assentos, a latência chegou a cerca de 2 s no p95. Se a espera passa de 1 s, o pedido recebe 409 mesmo com o assento livre (venda perdida por contenção, não por assento ocupado).
- **Quando deixa de ser a escolha certa:** com milhares de pedidos por segundo sobre poucos assentos, ou com necessidade de escrever em mais de um banco (várias regiões). O limite é o MySQL primário.

## Escala: 10x e 100x

Só medi até 200 requisições concorrentes; o que segue é projeção, não medição.

- **Já aguenta:** muitas instâncias da API (a garantia está no banco), pedidos de assentos diferentes em paralelo (lock por linha, sem lock de setor) e a expiração (decidida pela data, sem rotina).
- **O que muda primeiro (10x):** a **leitura** do mapa de assentos (hoje, uma consulta por requisição): cache curto e réplica de leitura. Depois, um **filtro na frente**: semáforo por assento no Redis para recusar cedo quem certamente perderia, **com o banco ainda como árbitro** e comportamento seguro se o Redis cair (segue para o banco).
- **100x (estádio):** uma **sala de espera** por evento, que admite os compradores em lotes e limita os pedidos simultâneos ao que o MySQL aguenta; e **particionar por evento**, já que nenhuma transação cruza eventos. A reserva continua no mesmo mecanismo, só que com uma fração da concorrência chegando a ele.

## Sugestões de melhoria na regra de produto

A disputa é menor quando o produto não obriga todo mundo a querer o mesmo assento no mesmo instante:

1. **"Melhor assento disponível" por setor:** o comprador escolhe a categoria e a quantidade, e o **sistema** escolhe os assentos. A disputa por um assento específico some, e a reserva pode pular linhas travadas (`SKIP LOCKED`) em vez de esperar, o que praticamente elimina o 409 por contenção.
2. **Sala de espera com ordem de chegada** na abertura da venda: em vez de milhares de pedidos no segundo zero, uma fila virtual libera os compradores aos poucos.
3. **Limite de assentos por reserva** (por exemplo, 4): hoje não há limite, e um pedido grande tem mais chance de colidir e de segurar muitos assentos por 10 minutos. Limitar reduz a disputa e o abuso, e é uma regra de produto que ainda não foi definida.
