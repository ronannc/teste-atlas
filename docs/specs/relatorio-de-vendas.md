# Spec: Relatório de vendas do evento

Status: **aprovada e implementada** (Fase 5 do enunciado: relatório de vendas respondendo rápido com ~200 mil ingressos)

## 1. Objetivo

O organizador (dono do evento) e o admin consultam quanto o evento vendeu: totais, uma linha por setor e a curva por dia. O relatório precisa responder rápido mesmo com ~200 mil ingressos vendidos.

Rota: `GET /api/v1/events/{event}/sales-report` (Scramble: `/docs/api`).

## 2. Regras

1. **Venda** = reserva **confirmada e não cancelada**. Pendente, vencida e cancelada não são venda.
2. A venda é contada no **dia da confirmação** e a compra cancelada no **dia do cancelamento** (dias em **UTC**, como o resto do sistema). Mudar para o fuso do organizador seria regra de produto nova.
3. **Quem vê:** o organizador dono e o admin (Gate `viewSalesReport`, a mesma regra de `viewStats`). Outro organizador e o cliente recebem 403; sem login, 401.
4. **Filtros opcionais** `from` e `to` (`AAAA-MM-DD`, inclusive, UTC), com intervalo de no máximo **366 dias**. Valem para as vendas (pela confirmação) e para os cancelamentos (pelo cancelamento). Sem eles, cobre a vida inteira do evento.
5. A resposta tem: `summary` (vendidos, reservas confirmadas, receita em centavos, ticket médio, capacidade, ocupação de 0 a 1, e as compras canceladas), `by_sector` (todos os setores, mesmo sem venda), `by_day` (só dias com venda, em ordem) e `calculated_at`. Com filtro, a capacidade continua sendo a do evento inteiro.

## 3. Por que lê um resumo e não as reservas

Medi com 200 mil ingressos (106 mil reservas) no MySQL do Docker. Agregar na hora (por dia e por setor, mais as canceladas) levou **5 a 7 s**. A consulta por setor responde por ~4 s: junta 100 mil reservas, 200 mil itens e 200 mil assentos. Um índice cobrindo reduziu só a consulta por dia (de ~0,8 s para ~0,4 s) e não mudou a por setor, então o custo está em juntar 200 mil linhas a cada requisição, não em falta de índice.

Por isso o relatório lê um **resumo mantido pela conciliação**, o mesmo padrão dos indicadores (`event_stats`): só a rotina escreve, recalculando pelas datas, para não criar contador quente na hora da disputa por assento. O custo é um **atraso de até o intervalo da conciliação** (padrão 5 min), informado em `calculated_at`. Com o resumo, o mesmo relatório responde em **10 a 150 ms** (a primeira chamada inclui o aquecimento do PHP).

A fonte são as **reservas e os itens**, e não a tabela de ingressos: os ingressos são apagados depois da data do evento (retenção do CPF), e a reserva confirmada com seus itens permanece.

## 4. Modelo de dados

- `event_sales_daily` (PK `event_id, date`): `tickets_sold`, `reservations_confirmed`, `gross_cents`, `cancelled_reservations`, `cancelled_tickets`, `cancelled_cents`, `updated_at`.
- `event_sector_sales_daily` (PK `event_id, date, sector_id`): `tickets_sold`, `gross_cents`. O cancelamento apaga os itens, então por setor só existe o vendido.
- Índices novos em `reservations`: `(event_id, confirmed_at)` e `(event_id, cancelled_at)`, para a conciliação achar as reservas de um evento por data. Custo: uma entrada a mais por escrita nessas colunas, na reserva, na confirmação e no cancelamento.

## 5. Como é mantido

- **`reservations:reconcile`** (a cada 5 min, uma execução por vez) recalcula, para cada evento com reserva confirmada alterada desde a última execução, **só os dias afetados**: do dia da confirmação ao dia do cancelamento (`RecountEventSalesService`). Em regime, é o dia de hoje. Uma compra cancelada reabre o dia em que foi confirmada e o dia do cancelamento.
- O recálculo apaga as linhas do intervalo e grava as novas **na mesma transação**: o relatório nunca vê um dia pela metade. É idempotente e se corrige sozinho (recalcula pelas datas, não soma).
- **`php artisan sales:rebuild [--event=ID]`** reconstrói a história inteira, em janelas de 31 dias. Serve para o que existia antes do relatório (a conciliação só olha o que mudou) e para reparar qualquer divergência.

## 6. Seed de volume

`make seed-sales` (ou `make seed-sales n=50000`) roda o `SalesReportSeeder`, que **não** faz parte do `DatabaseSeeder`: cria um evento com ~200 mil ingressos em ~106 mil reservas de 1 a 4 assentos (23 setores, 2.000 compradores), vendidos em 30 dias com pico na abertura, mais ~3 mil compras canceladas e reservas vencidas. Leva alguns minutos (~3 no Docker), usa semente fixa do gerador aleatório e roda uma vez (se o evento "Relatório de vendas (seed)" existe, não faz nada). Ao final reconstrói o resumo.

## 7. Limitações

- Atraso de até 5 minutos (e mais, se a conciliação falhar). Quem precisar do número exato pode rodar `reservations:reconcile`.
- Dias sem venda não aparecem em `by_day`.
- Sem quebra por comprador nem por hora, e sem exportação.
- Em 100x, o resumo diário continua pequeno (dezenas de linhas por evento). O que cresce é o recálculo do dia corrente, que relê as reservas do dia: seria o primeiro ponto a revisitar (por exemplo, janelas por hora).
