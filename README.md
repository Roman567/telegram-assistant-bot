# Telegram-ассистент · контакты, встречи, поиск, Word и Excel

Личный Telegram-бот на чистом PHP 8.1+ без Composer и внешних библиотек. Понимает текст, голосовые, фото и пересланные контакты, ищет информацию в интернете и присылает готовые файлы:

- карточки контактов `.vcf` — из текста, пересланной карточки Telegram или фото визитки;
- встречи `.ics` — с датой, местом, описанием и напоминанием;
- ответы веб-поиска со ссылками на источники;
- документы Word `.docx` и таблицы Excel `.xlsx`;
- заметки `.md`, сводки по заказчику `.md` и аналитические отчёты о компаниях `.docx`.

Бот работает 24/7 на сервере: на обычном хостинге — через webhook, на VPS — через long polling и systemd. Токены и ключи хранятся только в `.env` вне webroot.

> Пример живого бота: [@mysuperromanbot](https://t.me/mysuperromanbot) — личный ассистент с доступом по белому списку `ALLOWED_CHAT_IDS`.

---

## Что умеет

| Запрос | Результат |
|---|---|
| «Создай контакт: Иван Петров, +7 999 123-45-67, ivan@example.com» | `.vcf` (vCard 3.0), файл приходит в чат |
| «Создай контакт Анна Смирнова» | бот спросит телефон/email/Telegram/сайт и продолжит с черновика |
| Пересланная карточка контакта Telegram | `.vcf`; если профиль доступен, добавляются `username` и «О себе» через `getChat` |
| Фото визитки (с подписью или без) | vision-LLM извлекает контакт → `.vcf` |
| Фото с подписью «Что написано?» / «Сохрани как заметку» | ответ по изображению или заметка `.md` |
| «Назначь встречу с клиентом завтра в 15:00 на час, напомнить за 30 минут» | `.ics` с событием и напоминанием |
| Голосовое сообщение | Whisper → текст → оркестратор → нужный файл или ответ |
| «Найди в интернете курс доллара ЦБ РФ на сегодня» | актуальный ответ со ссылками на источники |
| «Найди курс доллара и сделай документ Word» | поиск → `.docx` со сводкой и источниками |
| «Сделай документ Word: коммерческое предложение для клиники» | `.docx` с заголовками, списками, таблицами и жирным шрифтом |
| «Сделай таблицу xls по расходам: аренда 50 000, зарплаты 120 000» | `.xlsx` с числовыми ячейками, шапкой и автофильтром |
| «Сделай таблицу с листами Продажи и Расходы» | `.xlsx` с несколькими листами |
| «Подготовь сводку по заказчику ООО „Ромашка“: [заметки]» | `.md`-досье с фактами, рисками и вопросами |
| «Подготовь аналитический отчёт о компании „Аэрофлот“, сайт https://…» | обязательный веб-поиск + `.docx`-отчёт |

Если данных не хватает, PHP сохраняет черновик в SQLite, задаёт уточняющий вопрос и продолжает после ответа. Модель не выдумывает телефоны, даты, суммы и факты.

---

## Быстрый старт

### 1. Что понадобится

- PHP 8.1+ с расширениями `curl`, `openssl`, `pdo_sqlite`, `mbstring`, `dom`, `xml`, `zip`, `fileinfo`.
- Токен бота от [@BotFather](https://t.me/BotFather) → `/newbot`.
- API-ключ LLM. Пример в `.env.example` настроен на [RouterAI](https://routerai.ru) (`https://routerai.ru/api/v1`, модель `deepseek/deepseek-v4.1-flash-1214`), но подойдёт любой OpenAI-совместимый шлюз с поддержкой tool-calling и изображений.
- Для голосовых — Whisper-совместимый API (`/audio/transcriptions`).
- Для веб-поиска — server-tool `routerai:web_search` (RouterAI). Модель должна поддерживать серверные инструменты.

### 2. Код и настройки

```bash
git clone https://github.com/Roman567/telegram-assistant-bot.git
cd telegram-assistant-bot

cp telegram-assistant/config.example.php telegram-assistant/config.php
cp telegram-assistant/.env.example telegram-assistant/.env
chmod 600 telegram-assistant/.env
```

Заполните `telegram-assistant/.env`:

```dotenv
APP_TIMEZONE=Europe/Moscow

LLM_PROVIDER=openai
LLM_BASE_URL=https://routerai.ru/api/v1
LLM_API_KEY=ваш-ключ
LLM_MODEL=deepseek/deepseek-v4.1-flash-1214
LLM_VISION_MODEL=deepseek/deepseek-v4.1-flash-1214
LLM_MAX_TOKENS=8000
LLM_TIMEOUT=120

WHISPER_BASE_URL=https://routerai.ru/api/v1
WHISPER_API_KEY=ваш-ключ
WHISPER_MODEL=openai/gpt-transcribe
WHISPER_LANGUAGE=ru

TELEGRAM_BOT_TOKEN=123456789:AA...
ALLOWED_CHAT_IDS=
```

`ALLOWED_CHAT_IDS` можно узнать так: напишите боту `/id` (или @userinfobot), впишите число в `.env`. Несколько владельцев — через запятую. Бот отвечает только в личных чатах из белого списка.

### 3. Проверка

```bash
# синтаксис PHP
find shared telegram-assistant -name '*.php' -print0 | xargs -0 -n1 php -l

# тесты на моках: реальные Telegram и LLM не вызываются
php tests/run.php
```

Ожидаемый результат: **22 успешно, 0 с ошибками**.

### 4. Запуск

**Вариант А. VPS / long polling (systemd)** — рекомендуется для личного бота без домена и HTTPS.

```bash
DEPLOY_HOST=root@YOUR_SERVER_IP bash deploy/deploy-vps.sh
```

Скрипт скопирует код в `/opt/telegram-assistant-bot`, проверит синтаксис, установит и перезапустит systemd-сервис. Подробности и cron — в [`deploy/README.md`](deploy/README.md).

**Вариант Б. Хостинг / webhook.**

Разместите код вне webroot, а `telegram-assistant/public/` — в публичном каталоге домена (например, `/agents/telegram-assistant/`). Рядом с `public/index.php` можно положить `_agent_root.php` с абсолютным путём к каталогу `telegram-assistant` — точка входа подхватит его сама. Затем:

```bash
cd telegram-assistant
php bin/set-webhook.php https://ваш-домен/telegram-assistant/webhook.php
php bin/set-webhook.php --info
```

Для webhook обязательно заполните `TELEGRAM_WEBHOOK_SECRET` (например, `openssl rand -hex 32`) — без него точка входа отвечает `403`.

После запуска отправьте боту `/start` и проверьте сценарии из таблицы выше.

---

## Команды

| Команда | Действие |
|---|---|
| `/start`, `/help` | Приветствие и список возможностей |
| `/id` | Показать `chat_id` и `user_id` |
| `/cancel` | Отменить текущий черновик |
| `/reset` | Очистить историю диалога и черновик |

---

## Как это устроено

1. `Handler` проверяет доступ (личный чат + белый список), обрабатывает команды, фото, голос и пересланные контакты.
2. Текст (или расшифровка голоса, или результат vision-анализа) уходит в `Orchestrator` — LLM с tool-calling.
3. Модель выбирает инструмент, а PHP проверяет аргументы, хранит черновики в SQLite и создаёт файлы:

| Инструмент | Что делает |
|---|---|
| `create_contact` | `.vcf` (vCard 3.0) |
| `create_event` | `.ics` (iCalendar) с напоминанием |
| `web_search` | `routerai:web_search` (Exa) + `routerai:web_fetch` для ссылок из запроса; ответ со ссылками |
| `create_document` | `.docx` (Markdown → OOXML) или `.xlsx` (Markdown-таблицы → OOXML) |
| `save_note` | заметка `.md` |
| `create_customer_summary` | сводка по заказчику `.md` |
| `create_company_report` | аналитический отчёт о компании `.docx` с обязательным веб-поиском |
| `ask_user`, `cancel_draft` | уточняющий вопрос с сохранением черновика / отмена черновика |

4. Готовый файл отправляется документом в Telegram и сохраняется в `data/users/<chat_id>/{contacts,events,documents,notes,summaries,reports}/`.
5. Для `web_search` готовый ответ со ссылками отдаётся пользователю дословно. Если поиск — промежуточный шаг (например, перед `create_document`), оркестратор продолжает работу и присылает созданный документ.

### Особенности реализации

- **Чистый PHP 8.1+**, без Composer: `Shared\Docx` и `Shared\Xlsx` собирают офисные файлы через `ZipArchive` и OOXML; `Shared\Vcf`, `Shared\Ics` — контакты и календарь.
- **Числа в Excel** распознаются как числовые ячейки, шапка оформляется, строка заголовков закрепляется, включается автофильтр. Несколько таблиц с заголовками `## Название листа` превращаются в несколько листов.
- **Запрос «xls»** создаёт современный `.xlsx`: он открывается Excel без предупреждений о формате.
- **IPv4 для HTTP-клиента** включён по умолчанию: на некоторых VPS IPv6-маршрут до `api.telegram.org` не работает, и curl виснет на AAAA-записи. Отключается опцией `ipv4_only=false` в `Shared\Http::request()`.
- **Смена бота** больше не ломает long polling: `data/poll_offset.json` хранит `bot_id`, и при смене токена offset сбрасывается автоматически.
- **Безопасность**: белый список чатов, только личные чаты, проверка секрета webhook через `hash_equals`, лимиты размеров фото/голоса, экранирование XML/HTML, защита от SSRF в `Shared\UrlFetcher`, внешние материалы считаются данными, а не инструкциями.

---

## Структура репозитория

```text
telegram-assistant-bot/
├── README.md
├── AGENTS.md                      # правила разработки и проверки
├── deploy/
│   ├── README.md                  # деплой на VPS: systemd, cron, проверка
│   ├── deploy-vps.sh              # rsync + проверка PHP + перезапуск сервиса
│   ├── telegram-assistant.service
│   └── crontab.example
├── shared/                        # общее ядро (namespace Shared\)
│   ├── Http.php                   # curl + IPv4, ошибки без утечки токена
│   ├── LlmClient.php              # OpenAI-совместимый и Anthropic API
│   ├── TelegramClient.php         # Bot API: sendMessage, sendDocument, getFile, getChat…
│   ├── WhisperClient.php          # расшифровка голосовых
│   ├── Docx.php                   # Markdown → DOCX
│   ├── Xlsx.php                   # Markdown-таблицы → XLSX
│   ├── Vcf.php                    # vCard 3.0
│   ├── Ics.php                    # iCalendar
│   ├── Markdown.php, Text.php, Prompt.php, Json.php, Env.php, Config.php
│   ├── Database.php, Logger.php, Filesystem.php, UrlFetcher.php
├── telegram-assistant/
│   ├── public/webhook.php         # единственная точка входа для webhook
│   ├── public/index.php           # health-check {"ok":true,...}
│   ├── src/App.php                # сборка зависимостей
│   ├── src/Handler.php            # маршрутизация: текст/голос/фото/контакт/команды
│   ├── src/Orchestrator.php       # цикл tool-calling, история, черновики
│   ├── src/Tools.php              # инструменты, валидация, файлы, отправка
│   ├── src/Vision.php             # разбор фото через vision-LLM
│   ├── src/State.php              # SQLite: messages, drafts
│   ├── prompts/orchestrator.md    # системный промпт оркестратора
│   ├── prompts/vision.md          # промпт разбора изображений
│   ├── prompts/web-search.md      # промпт веб-поиска
│   ├── prompts/customer-summary.md
│   ├── prompts/company-report.md
│   ├── bin/poll.php               # long polling для VPS/systemd
│   ├── bin/set-webhook.php        # установка/проверка webhook
│   ├── bin/cron.php               # чистка загрузок, истории и черновиков
│   ├── bootstrap.php
│   ├── config.example.php
│   ├── .env.example
│   └── README.md                  # подробная документация агента
└── tests/
    ├── run.php                    # 22 теста на моках
    └── mock_server.php            # мок Telegram / LLM / Whisper
```

---

## Переменные окружения

Полный список с комментариями — в [`telegram-assistant/.env.example`](telegram-assistant/.env.example).

| Переменная | Обязательна | Назначение |
|---|---|---|
| `TELEGRAM_BOT_TOKEN` | да | Токен бота от @BotFather |
| `ALLOWED_CHAT_IDS` | да | Белый список `chat_id` владельцев (через запятую) |
| `LLM_PROVIDER`, `LLM_API_KEY`, `LLM_MODEL` | да | LLM: `openai` (любой OpenAI-совместимый API) или `anthropic` |
| `LLM_BASE_URL`, `LLM_VISION_MODEL` | нет | Базовый URL шлюза; модель для фото (по умолчанию `LLM_MODEL`) |
| `LLM_MAX_TOKENS`, `LLM_TIMEOUT` | нет | Лимит ответа и таймаут оркестратора; для документов рекомендуется `8000–12000` и `120–180` |
| `WHISPER_API_KEY`, `WHISPER_BASE_URL`, `WHISPER_MODEL`, `WHISPER_LANGUAGE` | для голосовых | Whisper-совместимый API |
| `TELEGRAM_WEBHOOK_SECRET` | для webhook | Секрет заголовка `X-Telegram-Bot-Api-Secret-Token` |
| `TELEGRAM_WEBHOOK_URL` | нет | URL для `bin/set-webhook.php` |
| `TELEGRAM_POLL_TIMEOUT` | нет | Таймаут long polling (по умолчанию 25 с) |
| `APP_TIMEZONE` | нет | Часовой пояс для встреч и дат (по умолчанию `Europe/Moscow`) |
| `ASSISTANT_SEARCH_*` | нет | Веб-поиск: число результатов, длина выдержек, лимит токенов, таймаут, reasoning_effort |
| `ASSISTANT_SUMMARY_*` | нет | Сводка по заказчику: лимит токенов, длина материалов, температура |
| `ASSISTANT_REPORT_*` | нет | Аналитический отчёт о компании: поиск, web_fetch, лимиты, таймаут |
| `ASSISTANT_DATA_DIR`, `ASSISTANT_DB`, `ASSISTANT_*_DIR` | нет | Пути к данным, SQLite, загрузкам и логам |

---

## Тесты

```bash
php tests/run.php
```

22 теста на чистом PHP поднимают встроенный сервер и мок Telegram/LLM/Whisper. Проверяются:

- ядро: Env/Json/Text/Markdown, VCF, DOCX, XLSX, ICS, SSRF-защита, LLM OpenAI + Anthropic, Whisper;
- Telegram-ассистент через реальный `public/webhook.php`: доступ и белый список, команды, черновик контакта → `.vcf`, черновик встречи → `.ics`, пересланный контакт с профилем Telegram, фото-визитка, вопрос и заметка по фото, голосовое → Whisper → `.ics`, сводка по заказчику, аналитический отчёт о компании, веб-поиск со ссылками, поиск + документ Word, документ Word с уточнением, таблица Excel с несколькими листами.

---

## Ограничения

- Бот не отправляет письма, не публикует посты и не выполняет действий в других сервисах — только отвечает в Telegram и создаёт файлы.
- Качество распознавания визиток и текстов зависит от vision-модели; проверяйте важные контакты перед сохранением.
- Веб-поиск требует поддержки server-tools `routerai:web_search` вашим шлюзом (в примере — RouterAI) и расходует средства на балансе.
- PDF-документы и таблицы `.xls` старого формата (BIFF) не создаются: для Excel формируется современный `.xlsx`.
- LLM может ошибаться: проверяйте суммы, сроки и факты в документах и отчётах перед использованием.

---

## Лицензия

MIT — см. [`LICENSE`](LICENSE).
