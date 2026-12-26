#!/usr/bin/env bash
# ============================================================================
# Деплой Telegram-ассистента на VPS (Ubuntu/Debian, systemd, long polling).
#
# Использование:
#   DEPLOY_HOST=root@YOUR_SERVER_IP bash deploy/deploy-vps.sh
#   DEPLOY_HOST=root@YOUR_SERVER_IP SSH_KEY=~/.ssh/id_ed25519 bash deploy/deploy-vps.sh
#
# Переменные:
#   DEPLOY_HOST  — обязательна: user@host вашего VPS
#   SSH_KEY      — путь к приватному ключу (по умолчанию ~/.ssh/id_ed25519)
#   REMOTE_DIR   — каталог на сервере (по умолчанию /opt/telegram-assistant-bot)
#   BACKUP_DIR   — каталог резервных копий (по умолчанию /var/backups/telegram-assistant-bot)
#
# Скрипт:
#   1) делает резервную копию .env, config.php и data/ на сервере;
#   2) синхронизирует код (не перезаписывая .env, config.php, data);
#   3) проверяет синтаксис PHP;
#   4) устанавливает/обновляет systemd-сервис и перезапускает его.
# ============================================================================
set -euo pipefail

if [[ -z "${DEPLOY_HOST:-}" ]]; then
  echo "Ошибка: укажите DEPLOY_HOST=user@YOUR_SERVER_IP" >&2
  echo "Пример: DEPLOY_HOST=root@203.0.113.10 bash deploy/deploy-vps.sh" >&2
  exit 1
fi

DEPLOY_HOST="${DEPLOY_HOST}"
SSH_KEY="${SSH_KEY:-$HOME/.ssh/id_ed25519}"
REMOTE_DIR="${REMOTE_DIR:-/opt/telegram-assistant-bot}"
BACKUP_DIR="${BACKUP_DIR:-/var/backups/telegram-assistant-bot}"
REPO_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SSH_CMD=(ssh -i "${SSH_KEY}" -o ConnectTimeout=15)

echo "→ Резервная копия .env, config.php и data на ${DEPLOY_HOST}"
"${SSH_CMD[@]}" "${DEPLOY_HOST}" "set -e
  mkdir -p '${BACKUP_DIR}' '${REMOTE_DIR}/telegram-assistant/data'
  cd '${REMOTE_DIR}/telegram-assistant'
  ts=\$(date +%Y%m%d-%H%M%S)
  if [ -f .env ]; then
    tar czf '${BACKUP_DIR}/backup-'\${ts}'.tgz' .env config.php data 2>/dev/null || true
    ls -1t '${BACKUP_DIR}'/backup-*.tgz | head -1
  fi
"

echo "→ Синхронизация кода в ${REMOTE_DIR}/"
rsync -az --delete \
  --exclude '.git' --exclude '.env' --exclude '**/.env' \
  --exclude 'config.php' --exclude '**/config.php' \
  --exclude '**/data' --exclude 'tests' --exclude '.DS_Store' \
  -e "ssh -i ${SSH_KEY} -o ConnectTimeout=15" \
  "${REPO_DIR}/" "${DEPLOY_HOST}:${REMOTE_DIR}/"

echo "→ Проверка PHP, установка systemd-сервиса и запуск"
"${SSH_CMD[@]}" "${DEPLOY_HOST}" bash -s -- "${REMOTE_DIR}" <<'REMOTE'
set -euo pipefail
REMOTE_DIR="$1"
cd "${REMOTE_DIR}"
if [ ! -f telegram-assistant/.env ]; then
  echo "Ошибка: ${REMOTE_DIR}/telegram-assistant/.env не найден." >&2
  echo "Создайте его из telegram-assistant/.env.example, заполните токен и ключи (chmod 600)." >&2
  exit 1
fi
if [ ! -f telegram-assistant/config.php ]; then
  cp telegram-assistant/config.example.php telegram-assistant/config.php
fi
find shared telegram-assistant -name '*.php' -print0 | xargs -0 -n1 php -l >/dev/null
chmod 600 telegram-assistant/.env
chmod 700 telegram-assistant/data
if command -v systemctl >/dev/null 2>&1; then
  cp deploy/telegram-assistant.service /etc/systemd/system/telegram-assistant.service
  systemctl daemon-reload
  systemctl enable telegram-assistant >/dev/null 2>&1 || true
  systemctl restart telegram-assistant
  sleep 3
  systemctl is-active telegram-assistant
  journalctl -u telegram-assistant -n 8 --no-pager
else
  echo "systemd не найден. Запустите вручную: php ${REMOTE_DIR}/telegram-assistant/bin/poll.php"
fi
REMOTE

echo "Готово. Логи: ssh -i ${SSH_KEY} ${DEPLOY_HOST} 'journalctl -u telegram-assistant -f'"
