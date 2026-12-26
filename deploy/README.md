# Деплой на VPS (long polling, systemd)

Инструкция для Ubuntu/Debian VPS с SSH-доступом. Бот работает 24/7 без публичного домена и webhook: `bin/poll.php` сам вызывает `deleteWebhook` и забирает обновления через `getUpdates`.

## 1. Пакеты на сервере

```bash
apt-get update
apt-get install -y php-cli php-curl php-sqlite3 php-mbstring php-xml php-zip rsync
```

Проверьте расширения: `php -m | grep -E 'curl|zip|sqlite|mbstring|dom|xml'`.

## 2. Первичная настройка

```bash
# на локальной машине
DEPLOY_HOST=root@YOUR_SERVER_IP REMOTE_DIR=/opt/telegram-assistant-bot \
  bash deploy/deploy-vps.sh
```

При первом запуске скрипт остановится с подсказкой, потому что на сервере ещё нет `.env`. Создайте его:

```bash
ssh root@YOUR_SERVER_IP
cd /opt/telegram-assistant-bot/telegram-assistant
cp .env.example .env
nano .env          # TELEGRAM_BOT_TOKEN, ALLOWED_CHAT_IDS, LLM_API_KEY, WHISPER_API_KEY
chmod 600 .env
exit
```

Затем повторите деплой:

```bash
DEPLOY_HOST=root@YOUR_SERVER_IP bash deploy/deploy-vps.sh
```

Скрипт:

1. делает резервную копию `.env`, `config.php` и `data/` в `/var/backups/telegram-assistant-bot/`;
2. синхронизирует код в `/opt/telegram-assistant-bot` (секреты и данные не перезаписываются);
3. проверяет синтаксис PHP;
4. копирует `deploy/telegram-assistant.service` в `/etc/systemd/system/`, включает и перезапускает сервис.

## 3. Обслуживание по cron

```cron
17 * * * * /usr/bin/php /opt/telegram-assistant-bot/telegram-assistant/bin/cron.php >> /opt/telegram-assistant-bot/telegram-assistant/data/logs/cron.log 2>&1
```

Скрипт чистит временные фото и голосовые старше 7 дней, подрезает старую историю и удаляет заброшенные черновики. Готовый пример — в [`crontab.example`](crontab.example).

## 4. Проверка

```bash
systemctl is-active telegram-assistant
journalctl -u telegram-assistant -n 30 --no-pager
tail -n 30 /opt/telegram-assistant-bot/telegram-assistant/data/logs/assistant.log
```

Признаки нормальной работы:

- `systemctl is-active` → `active`;
- в журнале есть строка `Long polling @ваш_бот (timeout 25s)`;
- нет повторяющихся `Ошибка long polling`;
- бот отвечает на `/help`, `/id` и команды из README.

## 5. Если Telegram API недоступен

На некоторых VPS IPv6-маршрут до `api.telegram.org` не работает: curl выбирает AAAA-запись и висит до таймаута. В `shared/Http.php` IPv4 включён принудительно (`CURLOPT_IPRESOLVE = CURL_IPRESOLVE_V4`). Проверить сеть:

```bash
curl -4 -sS -m 15 -o /dev/null -w '%{http_code}\n' https://api.telegram.org/
```

Если бот перестал отвечать после замены токена, перезапустите сервис: `poll_offset.json` хранит `bot_id`, и при смене бота offset сбрасывается автоматически.

## 6. Резервные копии

```bash
ssh root@YOUR_SERVER_IP 'tar czf /var/backups/telegram-assistant-bot/manual-$(date +%Y%m%d-%H%M).tgz -C /opt/telegram-assistant-bot/telegram-assistant .env config.php data'
```

Храните копии вне сервера: в них `.env`, SQLite-база диалогов и созданные пользователем файлы.

## Альтернатива: webhook на хостинге

Если есть домен с HTTPS и PHP 8.1+, положите `telegram-assistant/public/` в публичный каталог, а остальной код — вне webroot. Заполните `TELEGRAM_WEBHOOK_SECRET` и установите webhook:

```bash
cd telegram-assistant
php bin/set-webhook.php https://YOUR_DOMAIN/telegram-assistant/webhook.php
php bin/set-webhook.php --info
```
