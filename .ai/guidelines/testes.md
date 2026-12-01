# Testes

- Framework: **Pest**. Rodar com `make test` (filtro opcional: `make test f=NomeDoTeste`).
- Os testes rodam em **MySQL real**, no banco `atlas_testing` (criado automaticamente), configurado no `phpunit.xml`. Não use SQLite em memória: ele não reproduz locks e concorrência, que são o ponto central do teste técnico.
- Estrutura: `tests/Feature/Api/V1/<Contexto>/` com um arquivo por operação (`StoreEventTest`, `IndexEventTest`...). Cubra sucesso, validação (422), não autenticado (401), sem permissão (403) e acesso ao recurso de outro dono.
- Cobertura obrigatória nas fases 1 a 3: fluxos de cadastro e listagem, reserva sem duplicidade, expiração da reserva, confirmação com geração única de ingresso, notificação com retry e idempotência, cancelamento.
- Chamadas HTTP ao provedor são simuladas nos testes unitários e de feature (`Http::fake`). A integração real é validada pelo ambiente Docker.
- O teste de carga (50+ requisições concorrentes disputando 10 assentos) é um script à parte, com evidência no README.
