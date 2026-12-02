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
