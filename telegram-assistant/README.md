# Telegram-ассистент (агент коммуникаций)

Личный Telegram-ассистент-оркестратор. Понимает текст, голосовые, фото и пересланные контакты, ищет информацию в интернете и превращает данные в файлы контактов `.vcf`, встреч `.ics`, заметок `.md`, документов Word `.docx`, таблиц Excel `.xlsx`, сводок по заказчику `.md` и аналитических отчётов о компаниях `.docx`.

## Что умеет

- **Текст** → LLM-оркестратор с tool-calling (`create_contact`, `create_event`, `web_search`, `create_document`, `save_note`, `create_customer_summary`, `create_company_report`, `ask_user`, `cancel_draft`).
- **Веб-поиск по запросу** → `web_search` с server-tool RouterAI (`routerai:web_search`, движок Exa; для ссылок из запроса — `routerai:web_fetch`), промпт `prompts/web-search.md`. Бот отвечает актуальной информацией со списком источников: курсы, погода, новости, цены, проверка фактов. Поиск можно совместить с созданием документа: «Найди курс доллара и сделай документ Word».
- **Документы Word (`.docx`) и таблицы Excel (`.xlsx`)** → инструмент `create_document`. Для Word оркестратор передаёт готовый Markdown (заголовки, абзацы, списки, таблицы, жирный шрифт), PHP собирает `.docx` через `Shared\Docx`. Для Excel — одну или несколько Markdown-таблиц (каждая с заголовком `## Название листа` становится отдельным листом), PHP собирает `.xlsx` через `Shared\Xlsx` (числовые ячейки, шапка, автофильтр, закрепление строки). Если содержание не указано — уточняющий вопрос и черновик. Запрос «xls» создаёт современный `.xlsx`, который открывается Excel без предупреждений.
- **Аналитический отчёт о компании по открытым источникам** → обязательный веб-поиск через server-tools RouterAI (`routerai:web_search` + `routerai:web_fetch` для ссылок из сообщения), промпт `prompts/company-report.md` (аналитик пресейла: профиль, финансы, ИТ-ландшафт, ЛПР, триггеры, карта возможностей, риски, вопросы на встречу), результат конвертируется в `.docx` (`Shared\Docx`) и приходит документом в чат. Если компания не названа или найдено несколько организаций — уточняющий вопрос и черновик.
- **Сводка по заказчику** → отдельный LLM-вызов по промпту `prompts/customer-summary.md`: досье перед встречей/переговорами с фактами, болями, лицами, историей, рисками, вопросами и пробелами в данных. Сохраняется в `.md` и приходит документом в чат. Материалы и название заказчика пользователь присылает текстом (или голосом/фото с подписью); если данных не хватает, бот задаёт уточняющий вопрос и хранит черновик.
- **Голосовое** → скачивание из Telegram → Whisper API → текст → оркестратор. Ответы бота всегда текстовые/файловые, без озвучки.
- **Фото** → vision-LLM возвращает JSON с рекомендуемым действием:
  - извлечь контакт с визитки → `.vcf`;
  - прочитать текст;
  - ответить на вопрос по изображению;
  - сохранить как заметку → `.md`.
- **Пересланный контакт Telegram** → `.vcf` без LLM; бот дополнительно запрашивает `getChat` и, если профиль доступен, добавляет в карточку `username` и поле «О себе».
- **Уточняющие вопросы.** PHP проверяет обязательные поля. Если данных не хватает (например, у контакта нет телефона/email/Telegram/сайта, у встречи — времени начала, у документа — формата или содержания, у сводки — названия заказчика или материалов, у отчёта — названия компании), черновик сохраняется в SQLite, бот задаёт вопрос, а после ответа продолжает с того же места.
- **Результаты** приходят документом в Telegram и сохраняются копией в `data/users/<chat_id>/{contacts,events,documents,notes,summaries,reports}/`.

## Доступ

- Только владелец: белый список `ALLOWED_CHAT_IDS` (несколько ID — через запятую).
- Только личные чаты (`chat.type === "private"`). Сообщения из групп и от чужих чатов игнорируются и не тратят API.
- Webhook проверяет заголовок `X-Telegram-Bot-Api-Secret-Token`; значение задаётся в `TELEGRAM_WEBHOOK_SECRET` и передаётся Telegram при установке webhook.

## Файлы

```text
telegram-assistant/
├── public/webhook.php      # единственная публичная точка входа для Telegram
├── public/index.php        # health-check {"ok":true,...}
├── src/App.php             # сборка зависимостей
├── src/Handler.php         # маршрутизация: текст/голос/фото/контакт/команды
├── src/Orchestrator.php    # цикл tool-calling, история, черновики в промпте
├── src/Tools.php           # схемы инструментов, валидация, создание файлов, отправка
├── src/Vision.php          # разбор фото через vision-LLM
├── src/State.php           # SQLite: messages, drafts
├── prompts/orchestrator.md # системный промпт оркестратора (редактируйте под задачу)
├── prompts/vision.md       # промпт разбора изображений
├── prompts/web-search.md   # промпт веб-поиска по запросу (ответ + источники)
├── prompts/customer-summary.md # промпт сводки по заказчику (роль, контекст, задача, формат, правила)
├── prompts/company-report.md   # промпт аналитика пресейла: отчёт о компании по открытым источникам
├── bin/set-webhook.php     # установка/проверка webhook
├── bin/poll.php            # long polling для VPS/systemd (альтернатива webhook)
├── bin/cron.php            # чистка временных загрузок, истории и старых черновиков
├── config.example.php      # настройки, читающие env
└── .env                    # секреты (создаётся вручную, не коммитится)
```

`src/`, `prompts/`, `config.php`, `.env`, `data/` лежат **вне webroot** — в интернет смотрит только `public/`.

## Настройка

1. Создайте бота у [@BotFather](https://t.me/BotFather) → `/newbot`, получите токен.
2. Скопируйте конфиг и окружение:
   ```bash
   cp config.example.php config.php
   cp ../.env.example .env
   chmod 600 .env
   ```
3. Заполните `.env`:
   ```dotenv
   APP_TIMEZONE=Europe/Moscow
   TELEGRAM_BOT_TOKEN=123456:AA...
   TELEGRAM_WEBHOOK_SECRET=<openssl rand -hex 32>
   TELEGRAM_WEBHOOK_URL=https://example.com/agents/telegram-assistant/webhook.php
   ALLOWED_CHAT_IDS=123456789

   LLM_PROVIDER=openai
   LLM_BASE_URL=https://api.openai.com/v1
   LLM_API_KEY=...
   LLM_MODEL=<модель с поддержкой tool-calling>
   LLM_VISION_MODEL=<vision-модель; если пусто — LLM_MODEL>

   WHISPER_BASE_URL=https://api.openai.com/v1
   WHISPER_API_KEY=...
   WHISPER_MODEL=whisper-1
   WHISPER_LANGUAGE=ru
   ```
   `ALLOWED_CHAT_IDS` можно узнать через @userinfobot или из `data/logs/assistant.log`: при сообщении из чата вне белого списка туда пишется `chat_id`, но сам бот чужим чатам не отвечает. После добавления в белый список команда `/id` покажет `chat_id` и `user_id`.
4. Проверьте конфигурацию:
   ```bash
   php ../.opencode/skills/agent-setup/scripts/check.php
   # при желании: php ../.opencode/skills/agent-setup/scripts/check.php --live
   ```
5. Задеплойте (см. корневой `README.md` и `deploy/deploy.sh`) и установите webhook:
   ```bash
   php bin/set-webhook.php https://example.com/agents/telegram-assistant/webhook.php
   php bin/set-webhook.php --info
   ```
   Альтернатива без аргумента: `TELEGRAM_WEBHOOK_URL` в `.env`, затем `php bin/set-webhook.php`. Удалить webhook: `php bin/set-webhook.php --delete`.
6. Добавьте cron для обслуживания (например, раз в час):
   ```cron
   17 * * * * /usr/bin/php /opt/telegram-assistant-bot/telegram-assistant/bin/cron.php >> /opt/telegram-assistant-bot/telegram-assistant/data/logs/cron.log 2>&1
   ```
7. Напишите боту `/start` и проверьте сценарии из раздела «Примеры».

## Команды бота

| Команда | Действие |
|---|---|
| `/start`, `/help` | Приветствие и список возможностей |
| `/id` | Показать `chat_id` и `user_id` |
| `/cancel` | Отменить текущий черновик |
| `/reset` | Очистить историю диалога и черновик |

## Примеры запросов

- «Создай контакт: Иван Петров, +7 999 123-45-67, ivan@example.com»
- «Запиши встречу с командой завтра в 15:00 на час, переговорная „Москва“»
- «Создай контакт Анна Смирнова» → бот спросит телефон/email/Telegram/сайт → «+7 999 000-11-22» → пришлёт `.vcf`
- Голосовое: «Создай встречу 20 декабря в 15:00 с командой»
- Фото визитки с подписью «Извлеки контакт в vcf» или без подписи
- Фото с подписью «Что написано на фото?» / «Сохрани как заметку»
- Пересланная карточка контакта из Telegram
- «Подготовь сводку по заказчику ООО „Ромашка“: созвонились с Иваном, нужна автоматизация поддержки, бюджет 2 млн» → `.md`-сводка с фактами, рисками, вопросами и пробелами
- «Сводка по заказчику» → бот спросит название и материалы → пришлёт `.md`
- «Подготовь аналитический отчёт о компании „Аэрофлот“, ЛПР — ИТ-директор, наши услуги — ИБ и облака, сайт https://www.aeroflot.ru» → веб-поиск + `.docx`-отчёт
- «Сделай отчёт по компании ООО „Ромашка“» → бот найдёт открытые источники и пришлёт `.docx`
- «Найди в интернете курс доллара на сегодня» → ответ с актуальным курсом и ссылками на источники
- «Найди, какая погода в Париже завтра» → краткий прогноз со ссылками
- «Найди курс доллара и сделай документ Word» → поиск + `.docx` со сводкой и источниками
- «Сделай документ Word: коммерческое предложение для клиента» → `.docx` с заголовками, списками и таблицами
- «Сделай таблицу xls по расходам: аренда 50 000, зарплаты 120 000, маркетинг 30 000» → `.xlsx` с числовыми ячейками и шапкой
- «Сделай документ Word» → бот спросит, о чём документ → после ответа пришлёт `.docx`

## Как устроена оркестрация

1. `Handler` проверяет доступ, команды и тип сообщения.
2. Текст (или расшифровка голоса, или результат vision-анализа) передаётся в `Orchestrator::handleTurn()`.
3. В системный промпт подставляются текущие дата/время, часовой пояс и активный черновик из SQLite.
4. LLM возвращает либо обычный текст, либо вызов инструмента. `Tools::execute()` валидирует и нормализует аргументы, объединяет их с черновиком и:
   - при нехватке полей сохраняет черновик и возвращает `needs_clarification` — оркестратор сразу отправляет вопрос пользователю (без лишнего вызова LLM);
   - при успехе создаёт файл, отправляет его документом в чат, очищает черновик и возвращает `status: ok`.
5. После успешного инструмента оркестратор делает финальный текстовый ответ и сохраняет его в историю. Для `web_search` готовый ответ со ссылками возвращается пользователю дословно; если поиск был промежуточным шагом (например, перед `create_document`), оркестратор продолжает работу и отдаёт финальный ответ по созданному файлу.

Черновики хранятся в таблице `drafts`, история — в `messages` базы `data/assistant.sqlite` (WAL). Временные фото и голосовые лежат в `data/uploads/` и чистятся cron-скриптом.

## Переменные окружения

| Переменная | Обязательна | Назначение |
|---|---|---|
| `TELEGRAM_BOT_TOKEN` | да | Токен бота |
| `TELEGRAM_WEBHOOK_SECRET` | да | Секрет заголовка Telegram; без него webhook отвечает `403` |
| `ALLOWED_CHAT_IDS` | да | Белый список chat_id |
| `LLM_PROVIDER`, `LLM_API_KEY`, `LLM_MODEL` | да | LLM (OpenAI-совместимый или Anthropic) |
| `LLM_BASE_URL` | нет | Для OpenAI-совместимого шлюза; по умолчанию `https://api.openai.com/v1` |
| `LLM_VISION_MODEL` | нет | Модель для фото; если пусто — `LLM_MODEL` |
| `WHISPER_API_KEY` | да (или `LLM_API_KEY`) | Ключ Whisper-совместимого API |
| `WHISPER_BASE_URL`, `WHISPER_MODEL`, `WHISPER_LANGUAGE` | нет | По умолчанию `https://api.openai.com/v1`, `whisper-1`, `ru` |
| `TELEGRAM_WEBHOOK_URL` | нет | URL для `bin/set-webhook.php` |
| `APP_TIMEZONE` | нет | По умолчанию `Europe/Moscow` |
| `ASSISTANT_DATA_DIR`, `ASSISTANT_DB`, `ASSISTANT_USERS_DIR`, `ASSISTANT_UPLOADS_DIR`, `ASSISTANT_LOGS_DIR` | нет | Переопределение путей данных |
| `ASSISTANT_HISTORY_MESSAGES`, `ASSISTANT_MAX_TOOL_ROUNDS`, `ASSISTANT_KEEP_UPLOADS_DAYS` | нет | Лимиты (20 сообщений, 6 раундов, 7 дней) |
| `LLM_MAX_TOKENS`, `LLM_TIMEOUT` | нет | Лимит ответа и таймаут оркестратора; для генерации документов рекомендуется `LLM_MAX_TOKENS=8000–12000` и `LLM_TIMEOUT=120–180` |
| `ASSISTANT_SEARCH_RESULTS`, `ASSISTANT_SEARCH_CHARS`, `ASSISTANT_SEARCH_MAX_TOKENS`, `ASSISTANT_SEARCH_TIMEOUT`, `ASSISTANT_SEARCH_REASONING_EFFORT` | нет | Веб-поиск: результатов (5), символов выдержки на результат (4000), лимит ответа (3000), таймаут (120 с), reasoning_effort (low) |
| `ASSISTANT_SUMMARY_MAX_TOKENS`, `ASSISTANT_SUMMARY_MAX_MATERIALS_CHARS`, `ASSISTANT_SUMMARY_TEMPERATURE` | нет | Сводка по заказчику: лимит ответа, длина материалов, температура (2500 / 16000 / 0.2) |
| `ASSISTANT_REPORT_MAX_TOKENS`, `ASSISTANT_REPORT_REASONING_EFFORT`, `ASSISTANT_REPORT_SEARCH_RESULTS`, `ASSISTANT_REPORT_SEARCH_CHARS`, `ASSISTANT_REPORT_FETCH_PAGES`, `ASSISTANT_REPORT_FETCH_TOKENS`, `ASSISTANT_REPORT_TIMEOUT` | нет | Отчёт о компании: лимит ответа (24000, с повтором до 32000), reasoning_effort (low), результатов поиска, символов выдержки, страниц и токенов web_fetch, таймаут (240 с) |
| `TELEGRAM_POLL_TIMEOUT` | нет | Таймаут long polling для `bin/poll.php` (по умолчанию 25 с) |

## Запуск на VPS (long polling)

На VPS без публичного HTTPS-домена ассистент запускается через `bin/poll.php` — он забирает обновления Telegram через `getUpdates` и передаёт их в тот же `Handler`. Webhook при этом не нужен и не должен быть установлен (`poll.php` сам вызывает `deleteWebhook`). Пример systemd-юнита — в `../deploy/telegram-assistant.service`, инструкция по деплою — в `../deploy/README.md`.

## Безопасность и эксплуатация

- Токен бота и ключи никогда не попадают в ответы и логи; `Shared\Http` не выводит URL с токеном в текст ошибок.
- Секрет webhook сравнивается через `hash_equals`; без настроенного секрета запросы отклоняются.
- Фото и голос ограничены по размеру (10 МБ и 20 МБ), скачанные файлы получают уникальные имена.
- Логи: `data/logs/assistant.log` (JSON-строки). Там только метаданные и тексты ошибок, без секретов.
- При ошибке LLM/Whisper бот отвечает вежливым сообщением, а подробности пишет в лог.

## Типичные проблемы

| Симптом | Что проверить |
|---|---|
| Webhook отвечает `403` | `TELEGRAM_WEBHOOK_SECRET` в `.env` совпадает с тем, что установлен через `set-webhook.php`; переустановите webhook |
| Бот молчит | `ALLOWED_CHAT_IDS` содержит ваш chat_id; чат личный; `bin/set-webhook.php --info` показывает `url` и `last_error_message` |
| «Не удалось обработать сообщение» | `data/logs/assistant.log`: ключ/модель LLM, лимиты, доступность API |
| Фото не распознаётся | `LLM_VISION_MODEL` поддерживает изображения; размер фото в лимите |
| Голос не распознаётся | `WHISPER_API_KEY`, `WHISPER_BASE_URL`, `WHISPER_MODEL`; формат OGG/Opus поддерживается выбранным провайдером |
| Встреча сохраняется не в том часовом поясе | `APP_TIMEZONE` в `.env`; модель получает текущее время в этом поясе |

## Тесты

Из корня репозитория: `php tests/run.php`. Сценарии ассистента прогоняются через настоящий `public/webhook.php` на встроенном сервере PHP с мок-сервером Telegram/LLM/Whisper: доступ, команды, черновик контакта → `.vcf`, черновик встречи → `.ics`, пересланный контакт (с профилем Telegram), фото-визитка, вопрос по фото, заметка с фото, голосовое → Whisper → `.ics`, поиск в интернете, поиск + документ, документ Word с уточнением, таблица Excel (несколько листов), сводка по заказчику и аналитический отчёт о компании.
