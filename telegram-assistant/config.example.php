<?php

declare(strict_types=1);

use Shared\Env;

$dataDir = Env::get('ASSISTANT_DATA_DIR', __DIR__ . '/data');

return [
    'timezone' => Env::get('APP_TIMEZONE', 'Europe/Moscow'),

    // Белый список chat_id владельца. Несколько ID — через запятую.
    'allowed_chat_ids' => Env::ids('ALLOWED_CHAT_IDS'),

    'telegram' => [
        'token' => Env::get('TELEGRAM_BOT_TOKEN', ''),
        'webhook_secret' => Env::get('TELEGRAM_WEBHOOK_SECRET', ''),
        'api_base' => Env::get('TELEGRAM_API_BASE', 'https://api.telegram.org'),
        'webhook_url' => Env::get('TELEGRAM_WEBHOOK_URL', ''),
        'timeout' => Env::int('TELEGRAM_TIMEOUT', 30),
        // Long polling для VPS (bin/poll.php): сколько секунд Telegram держит запрос getUpdates.
        'poll_timeout' => Env::int('TELEGRAM_POLL_TIMEOUT', 25),
    ],

    'llm' => [
        'provider' => Env::get('LLM_PROVIDER', 'openai'),
        'api_key' => Env::get('LLM_API_KEY', ''),
        'base_url' => Env::get('LLM_BASE_URL', ''),
        'model' => Env::get('LLM_MODEL', ''),
        'vision_model' => Env::get('LLM_VISION_MODEL', ''),
        'temperature' => Env::float('LLM_TEMPERATURE', 0.2),
        // Запас на генерацию документов в аргументах инструмента create_document.
        'max_tokens' => Env::int('LLM_MAX_TOKENS', 8000),
        'timeout' => Env::int('LLM_TIMEOUT', 120),
    ],

    'whisper' => [
        'api_key' => Env::get('WHISPER_API_KEY', Env::get('LLM_API_KEY', '')),
        'base_url' => Env::get('WHISPER_BASE_URL', 'https://api.openai.com/v1'),
        'model' => Env::get('WHISPER_MODEL', 'whisper-1'),
        'language' => Env::get('WHISPER_LANGUAGE', 'ru'),
        'timeout' => Env::int('WHISPER_TIMEOUT', 120),
    ],

    'storage' => [
        'data_dir' => $dataDir,
        'database' => Env::get('ASSISTANT_DB', $dataDir . '/assistant.sqlite'),
        'users_dir' => Env::get('ASSISTANT_USERS_DIR', $dataDir . '/users'),
        'uploads_dir' => Env::get('ASSISTANT_UPLOADS_DIR', $dataDir . '/uploads'),
        'logs_dir' => Env::get('ASSISTANT_LOGS_DIR', $dataDir . '/logs'),
    ],

    'prompts_dir' => __DIR__ . '/prompts',

    // Сводка по заказчику: генерация Markdown-файла через LLM.
    'summary' => [
        'max_tokens' => Env::int('ASSISTANT_SUMMARY_MAX_TOKENS', 2500),
        'max_materials_chars' => Env::int('ASSISTANT_SUMMARY_MAX_MATERIALS_CHARS', 16000),
        'temperature' => Env::float('ASSISTANT_SUMMARY_TEMPERATURE', 0.2),
    ],

    // Обычный веб-поиск по запросу (RouterAI server tool routerai:web_search).
    'search' => [
        'max_results' => Env::int('ASSISTANT_SEARCH_RESULTS', 5),
        'max_chars' => Env::int('ASSISTANT_SEARCH_CHARS', 4000),
        'max_tokens' => Env::int('ASSISTANT_SEARCH_MAX_TOKENS', 3000),
        'timeout' => Env::int('ASSISTANT_SEARCH_TIMEOUT', 120),
        // Для reasoning-моделей: low/medium/high; пустая строка — не передавать параметр.
        'reasoning_effort' => Env::get('ASSISTANT_SEARCH_REASONING_EFFORT', 'low'),
    ],

    // Аналитический отчёт о компании по открытым источникам (веб-поиск + DOCX).
    'report' => [
        // У reasoning-моделей часть лимита уходит на рассуждения, поэтому запас больше.
        'max_tokens' => Env::int('ASSISTANT_REPORT_MAX_TOKENS', 24000),
        'temperature' => Env::float('ASSISTANT_REPORT_TEMPERATURE', 0.2),
        'search_results' => Env::int('ASSISTANT_REPORT_SEARCH_RESULTS', 8),
        'search_chars' => Env::int('ASSISTANT_REPORT_SEARCH_CHARS', 5000),
        'fetch_pages' => Env::int('ASSISTANT_REPORT_FETCH_PAGES', 4),
        'fetch_tokens' => Env::int('ASSISTANT_REPORT_FETCH_TOKENS', 5000),
        'timeout' => Env::int('ASSISTANT_REPORT_TIMEOUT', 240),
        // Для reasoning-моделей: low/medium/high; пустая строка — не передавать параметр.
        'reasoning_effort' => Env::get('ASSISTANT_REPORT_REASONING_EFFORT', 'low'),
    ],

    'limits' => [
        'history_messages' => Env::int('ASSISTANT_HISTORY_MESSAGES', 20),
        'max_tool_rounds' => Env::int('ASSISTANT_MAX_TOOL_ROUNDS', 6),
        'max_photo_bytes' => 10 * 1024 * 1024,
        'max_voice_bytes' => 20 * 1024 * 1024,
        'keep_uploads_days' => Env::int('ASSISTANT_KEEP_UPLOADS_DAYS', 7),
    ],
];
