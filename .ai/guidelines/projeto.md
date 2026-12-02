# Projeto: API de venda de ingressos com assentos numerados

Teste técnico Back-end Sênior (PHP). API Laravel para venda relâmpago (flash sale) de ingressos com assentos numerados, em fases. O foco avaliado é raciocínio de engenharia sob concorrência e falha: nunca vender o mesmo assento duas vezes, notificação confiável e idempotente, resiliência quando o provedor cai e conformidade com a LGPD.

## Como trabalhar neste projeto

- Responda e documente em português do Brasil, com acentuação correta. Identificadores de código ficam em inglês.
- Este é um trabalho em pair programming. As **decisões arquiteturais são do usuário**: pergunte antes de propor, e só execute depois de aprovação explícita.
- Não adicione dependências, pastas base nem arquivos de documentação sem aprovação.
- O usuário precisa explicar cada escolha em entrevista técnica. Prefira código simples e fácil de alterar ao vivo a abstrações.

## Tudo roda em containers

Nada de PHP, Composer ou Node no host. Use os comandos do `Makefile` (veja `make help`) ou `docker compose exec`:

- `make up` / `make down` / `make ps` / `make logs s=<servico>`
- `make artisan c="migrate:status"`, `make composer c="require pacote/nome"`, `make tinker`
- `make test` (Pest em MySQL real, banco `atlas_testing`), `make pint` e `make stan` (Larastan)
- `make mysql`, `make redis-cli`

O pool do PHP-FPM da API fica em `.docker/app/php-fpm.conf` (30 processos, no lugar dos 5 do padrão da imagem, por causa do teste de carga). Portas e nome do projeto ficam em `.docker/.env`, não no `.env` do Laravel. Os arquivos de Docker ficam em `.docker/`, e o `docker-compose.yml` fica na raiz.

## Serviços da stack

`nginx` (API), `app` (PHP-FPM 8.5), `worker` (fila Redis), `scheduler`, `init` (instala dependências, migra e popula), `mysql` 8.4, `redis` 7 e `provider`.

`provider/` é um **segundo projeto Laravel**, o provedor de notificação simulado. É um projeto seco: sem Boost e sem configuração de IA própria (valem as da raiz). Só responde na rede interna, em `http://provider:8080` (`NOTIFICATION_PROVIDER_URL`). Seu modo "fora do ar" é o maintenance mode do Laravel (`make provider-down` e `make provider-up`, resposta 503 com `Retry-After`), e a rota `/up` continua 200 em manutenção. Comandos nele usam `make provider-artisan c="..."`.

`mailpit` recebe o SMTP do provedor (interface em `http://localhost:8025`). `grafana` (`http://localhost:3001`, `make grafana`) mostra o dashboard e os alertas das notificações; o usuário somente leitura do MySQL é recriado a cada `make up` pelo serviço `grafana-db`. Entregáveis do enunciado: `README.md`, `DECISIONS.md` e o ADR em `docs/adr/` (fonte `.md` e `.pdf`). Esses arquivos são do usuário: não os reescreva sem pedido.
