#!/bin/sh
# Executado pelo MySQL apenas na primeira inicialização do volume.
# Cria o banco usado pelos testes automatizados (MySQL real, para reproduzir locks e concorrência).
set -eu

mysql -uroot -p"${MYSQL_ROOT_PASSWORD}" <<SQL
CREATE DATABASE IF NOT EXISTS \`${MYSQL_DATABASE}_testing\`;
GRANT ALL PRIVILEGES ON \`${MYSQL_DATABASE}_testing\`.* TO '${MYSQL_USER}'@'%';
FLUSH PRIVILEGES;
SQL
