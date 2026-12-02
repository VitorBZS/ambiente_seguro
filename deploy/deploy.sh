#!/usr/bin/env bash
# =============================================================================
# Ambiente Seguro — deploy (executar NO SERVIDOR, dentro do projeto)
# Uso:  cd /var/www/ambiente-seguro && ./deploy/deploy.sh
# Requer: git, php (CLI) e que o .env já esteja configurado.
# =============================================================================
set -euo pipefail

APP_DIR="${APP_DIR:-$(cd "$(dirname "$0")/.." && pwd)}"
PHP_BIN="${PHP_BIN:-php}"

cd "$APP_DIR"

if [ ! -f .env ]; then
  echo "[ERRO] .env nao encontrado em $APP_DIR." >&2
  echo "       Copie de .env.example e configure antes de rodar o deploy." >&2
  exit 1
fi

echo "==> 1/3 Atualizando codigo (git pull)"
git pull --ff-only

echo "==> 2/3 Aplicando migracoes de banco"
"$PHP_BIN" database/migrate.php

# Importe o corpus RAG apenas quando necessario (1a vez ou corpus atualizado),
# pois reimporta os documentos aprovados. Descomente a linha abaixo nesses casos:
# echo "==> Importando corpus RAG"
# "$PHP_BIN" database/import_corpus.php

echo "==> 3/3 Permissoes"
# Ajuste se a aplicacao precisar escrever em alguma pasta (ex.: storage/):
# sudo chown -R www-data:www-data "$APP_DIR/storage" 2>/dev/null || true

echo "==> Deploy concluido."
