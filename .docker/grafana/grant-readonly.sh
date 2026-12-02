#!/bin/sh
# Cria (ou atualiza) o usuário MySQL SOMENTE LEITURA do Grafana e libera SELECT só nas tabelas que os painéis usam.
# Roda a cada `docker compose up`, como root, DEPOIS das migrations (não dá para dar GRANT em tabela que ainda não
# existe). É idempotente. A tabela `users` (e-mail, CPF) fica de fora de propósito: nenhum dado pessoal chega ao Grafana.
set -eu

mysql -h mysql -uroot -p"${MYSQL_ROOT_PASSWORD}" <<SQL
CREATE USER IF NOT EXISTS '${GRAFANA_DB_USER}'@'%' IDENTIFIED BY '${GRAFANA_DB_PASSWORD}' WITH MAX_USER_CONNECTIONS 10;
ALTER USER '${GRAFANA_DB_USER}'@'%' IDENTIFIED BY '${GRAFANA_DB_PASSWORD}' WITH MAX_USER_CONNECTIONS 10;
GRANT SELECT ON \`${DB_DATABASE}\`.\`notifications\` TO '${GRAFANA_DB_USER}'@'%';
GRANT SELECT ON \`${DB_DATABASE}\`.\`reservations\` TO '${GRAFANA_DB_USER}'@'%';
FLUSH PRIVILEGES;
SQL

echo "Usuário somente leitura '${GRAFANA_DB_USER}' pronto (notifications e reservations)."
