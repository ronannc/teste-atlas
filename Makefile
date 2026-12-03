.DEFAULT_GOAL := help
SHELL := /bin/sh

# UID/GID do usuário do host: evita arquivos de root no bind mount.
export DOCKER_UID := $(shell id -u)
export DOCKER_GID := $(shell id -g)

# Configuração do Docker (portas, nome do projeto) fica em .docker/.env.
# Criado a partir do exemplo se não existir. O .env do Laravel também entra na
# interpolação do compose (credenciais do MySQL); o .docker/.env vem por último e prevalece.
$(shell test -f .docker/.env || cp .docker/.env.example .docker/.env)
ENV_FILES := $(foreach f,.env .docker/.env,$(if $(wildcard $(f)),--env-file $(f)))

DC       := docker compose $(ENV_FILES)
APP      := $(DC) exec app
PROVIDER := $(DC) exec provider

# Argumentos: make artisan c="migrate:status" | make logs s=worker | make test f=NomeDoTeste
c ?=
s ?=
f ?=
n ?=

.PHONY: help
help: ## Lista os comandos disponíveis
	@awk 'BEGIN {FS = ":.*## "} /^[a-zA-Z0-9_-]+:.*## / {printf "  \033[36m%-18s\033[0m %s\n", $$1, $$2}' $(MAKEFILE_LIST)

##@ Ambiente

.PHONY: up
up: ## Sobe toda a stack (instala dependências, migra e popula na primeira vez)
	$(DC) up -d --build --remove-orphans
	@$(MAKE) --no-print-directory ps

.PHONY: down
down: ## Para e remove os containers (mantém os volumes)
	$(DC) down

.PHONY: restart
restart: ## Reinicia os containers (s=servico para um só)
	$(DC) restart $(s)

.PHONY: build
build: ## Reconstrói as imagens
	$(DC) build

.PHONY: ps
ps: ## Status dos containers
	$(DC) ps

.PHONY: logs
logs: ## Logs em tempo real (s=servico para filtrar)
	$(DC) logs -f --tail=100 $(s)

.PHONY: clean
clean: ## Remove containers E volumes (apaga banco e redis)
	$(DC) down -v --remove-orphans

##@ Aplicação

.PHONY: shell
shell: ## Shell no container da API
	$(DC) exec -it app bash

.PHONY: artisan
artisan: ## Executa artisan na API: make artisan c="migrate:status"
	$(APP) php artisan $(c)

.PHONY: composer
composer: ## Executa composer na API: make composer c="require pacote/nome"
	$(APP) composer $(c)

.PHONY: tinker
tinker: ## Abre o tinker da API
	$(DC) exec -it app php artisan tinker

.PHONY: migrate
migrate: ## Roda as migrations pendentes
	$(APP) php artisan migrate --force

.PHONY: fresh
fresh: ## Recria o banco do zero e popula (apaga os dados)
	$(APP) php artisan migrate:fresh --seed --force

.PHONY: seed
seed: ## Roda os seeders
	$(APP) php artisan db:seed --force

.PHONY: seed-sales
seed-sales: ## Popula ~200 mil ingressos para o relatório de vendas (n=quantidade)
	$(APP) env $(if $(n),SALES_SEED_TICKETS=$(n),) php artisan db:seed --class=SalesReportSeeder --force

.PHONY: test
test: ## Roda a suíte de testes (f=filtro opcional)
	$(APP) php artisan test $(if $(f),--filter=$(f),)

.PHONY: pint
pint: ## Formata o código com Pint
	$(APP) ./vendor/bin/pint

.PHONY: stan
stan: ## Análise estática (Larastan/PHPStan)
	$(APP) ./vendor/bin/phpstan analyse --memory-limit=512M

##@ Dados

.PHONY: mysql
mysql: ## Cliente MySQL dentro do container
	$(DC) exec -it mysql sh -c 'mysql -u"$$MYSQL_USER" -p"$$MYSQL_PASSWORD" "$$MYSQL_DATABASE"'

.PHONY: redis-cli
redis-cli: ## Cliente do Redis
	$(DC) exec -it redis redis-cli

##@ Provedor de notificação

.PHONY: provider-down
provider-down: ## Coloca o provedor "fora do ar" (maintenance mode, 503)
	$(PROVIDER) php artisan down --retry=60

.PHONY: provider-up
provider-up: ## Tira o provedor do modo "fora do ar"
	$(PROVIDER) php artisan up

.PHONY: provider-artisan
provider-artisan: ## Executa artisan no provedor: make provider-artisan c="about"
	$(PROVIDER) php artisan $(c)

.PHONY: provider-shell
provider-shell: ## Shell no container do provedor
	$(DC) exec -it provider bash

##@ Observabilidade

.PHONY: grafana
grafana: ## Mostra o endereço do Grafana (dashboard de notificações) e o usuário de desenvolvimento
	@echo "Grafana: http://localhost:$$(grep -E '^DOCKER_GRAFANA_PORT=' .docker/.env | cut -d= -f2)"
	@echo "Usuário e senha de desenvolvimento: veja GRAFANA_ADMIN_USER e GRAFANA_ADMIN_PASSWORD em .docker/.env"

.PHONY: grafana-db
grafana-db: ## Recria o usuário MySQL somente leitura do Grafana (roda sozinho a cada `make up`)
	$(DC) up grafana-db
