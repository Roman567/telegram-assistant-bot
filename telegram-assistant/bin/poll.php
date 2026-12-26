<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once dirname(__DIR__) . '/bootstrap.php';

use Shared\Filesystem;
use Shared\Text;
use TelegramAssistant\App;

/**
 * Long polling для VPS/systemd (на shared-хостинге используется webhook).
 * Забирает обновления Telegram через getUpdates и передаёт их в Handler.
 * Смещение хранится в data/poll_offset.json, чтобы после рестарта не терять апдейты.
 */
try {
    $logger = App::logger($config);
    $telegram = App::telegram($config);
    $handler = App::handler($config);

    $dataDir = rtrim((string)$config['storage']['data_dir'], '/');
    Filesystem::ensureDir($dataDir, 0700);
    $offsetFile = $dataDir . '/poll_offset.json';
    $offset = 0;
    $savedBotId = null;
    if (is_file($offsetFile)) {
        $saved = json_decode((string)@file_get_contents($offsetFile), true);
        if (is_array($saved) && isset($saved['offset'])) {
            $offset = max(0, (int)$saved['offset']);
            $savedBotId = isset($saved['bot_id']) ? (int)$saved['bot_id'] : null;
        }
    }

    $me = $telegram->getMe();
    $botId = (int)($me['id'] ?? 0);
    $username = (string)($me['username'] ?? 'unknown');
    // Offset относится к конкретному боту. Если токен заменили на другого бота,
    // старый offset может оказаться больше новых update_id и бот пропустит сообщения.
    if ($savedBotId !== $botId) {
        if ($offset > 0) {
            $logger->info('Бот сменился — сбрасываю offset long polling', [
                'saved_bot_id' => $savedBotId,
                'bot_id' => $botId,
                'old_offset' => $offset,
            ]);
        }
        $offset = 0;
    }
    try {
        $telegram->deleteWebhook(false);
    } catch (Throwable $e) {
        $logger->warning('Не удалось удалить webhook перед long polling', ['error' => Text::truncate($e->getMessage(), 300)]);
    }

    $pollTimeout = max(5, min(50, (int)($config['telegram']['poll_timeout'] ?? 25)));
    $logger->info('Long polling запущен', ['bot' => '@' . $username, 'bot_id' => $botId, 'timeout' => $pollTimeout, 'offset' => $offset]);
    echo 'Long polling @' . $username . ' (timeout ' . $pollTimeout . "s)\n";

    while (true) {
        try {
            $updates = $telegram->call('getUpdates', [
                'offset' => $offset,
                'timeout' => $pollTimeout,
                'allowed_updates' => ['message'],
            ], $pollTimeout + 15);

            if (!is_array($updates) || $updates === []) {
                continue;
            }
            foreach ($updates as $update) {
                if (!is_array($update)) {
                    continue;
                }
                if (isset($update['update_id'])) {
                    $offset = (int)$update['update_id'] + 1;
                }
                try {
                    $handler->handle($update);
                } catch (Throwable $e) {
                    $logger->error('Ошибка обработки обновления', [
                        'update_id' => $update['update_id'] ?? null,
                        'error' => Text::truncate($e->getMessage(), 400),
                    ]);
                }
                Filesystem::atomicWrite($offsetFile, json_encode(['offset' => $offset, 'bot_id' => $botId, 'updated_at' => gmdate('c')], JSON_UNESCAPED_UNICODE));
            }
        } catch (Throwable $e) {
            $logger->warning('Ошибка long polling', ['error' => Text::truncate($e->getMessage(), 400)]);
            sleep(5);
        }
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Ошибка запуска polling: ' . $e->getMessage() . "\n");
    exit(1);
}
