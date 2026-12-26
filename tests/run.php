<?php

declare(strict_types=1);

/**
 * Интеграционные и модульные тесты Telegram-ассистента. Чистый PHP, без Composer.
 * Запуск: php tests/run.php
 *
 * Тесты поднимают локальный мок-сервер и встроенный сервер PHP
 * (webhook Telegram-ассистента).
 */

require_once dirname(__DIR__) . '/shared/bootstrap.php';

use Shared\Docx;
use Shared\Env;
use Shared\Http;
use Shared\Ics;
use Shared\Json;
use Shared\JsonException;
use Shared\LlmClient;
use Shared\Logger;
use Shared\Markdown;
use Shared\TelegramClient;
use Shared\Text;
use Shared\UrlFetcher;
use Shared\Vcf;
use Shared\WhisperClient;
use Shared\Xlsx;
use TelegramAssistant\State;

$ROOT = dirname(__DIR__);
$TMP = sys_get_temp_dir() . '/at-tests-' . bin2hex(random_bytes(4));
mkdir($TMP, 0777, true);
$MOCK_DIR = $TMP . '/mock';
mkdir($MOCK_DIR, 0777, true);
$GLOBALS['ROOT'] = $ROOT;
$GLOBALS['TMP'] = $TMP;
$GLOBALS['MOCK_DIR'] = $MOCK_DIR;

$passed = 0;
$failed = 0;
$failures = [];

function test(string $name, callable $fn): void
{
    global $passed, $failed, $failures;
    try {
        $fn();
        $passed++;
        echo "  ✓ {$name}\n";
    } catch (Throwable $e) {
        $failed++;
        $failures[] = $name . ': ' . $e->getMessage();
        echo "  ✗ {$name}\n      " . $e->getMessage() . "\n";
    }
}

function assertTrue(mixed $condition, string $message = 'Условие не выполнено'): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function assertSame(mixed $expected, mixed $actual, string $message = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(($message !== '' ? $message . ': ' : '') . 'ожидалось ' . var_export($expected, true) . ', получено ' . var_export($actual, true));
    }
}

function assertContains(string $needle, string $haystack, string $message = ''): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException(($message !== '' ? $message . ': ' : '') . 'не найдено «' . $needle . '» в ' . Text::truncate($haystack, 300));
    }
}

function assertNotContains(string $needle, string $haystack, string $message = ''): void
{
    if (str_contains($haystack, $needle)) {
        throw new RuntimeException(($message !== '' ? $message . ': ' : '') . 'неожиданно найдено «' . $needle . '»');
    }
}

function assertThrows(callable $fn, string $messageContains = ''): void
{
    try {
        $fn();
    } catch (Throwable $e) {
        if ($messageContains !== '' && !str_contains($e->getMessage(), $messageContains)) {
            throw new RuntimeException('Исключение было, но текст не содержит «' . $messageContains . '»: ' . $e->getMessage());
        }
        return;
    }
    throw new RuntimeException('Ожидалось исключение, но его не было');
}

function freePort(): int
{
    $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!$sock) {
        throw new RuntimeException('Не удалось найти свободный порт: ' . $errstr);
    }
    $name = stream_socket_get_name($sock, false);
    fclose($sock);
    return (int)substr((string)$name, strrpos((string)$name, ':') + 1);
}

/**
 * @param list<string> $cmd
 * @param array<string, string> $extraEnv
 * @return array{proc:resource, port:int, log:string}
 */
function startServer(array $cmd, int $port, array $extraEnv, string $logFile): array
{
    $baseEnv = getenv();
    if (!is_array($baseEnv)) {
        $baseEnv = [];
    }
    $env = array_merge($baseEnv, $extraEnv);
    $descriptors = [
        0 => ['file', '/dev/null', 'r'],
        1 => ['file', $logFile, 'a'],
        2 => ['file', $logFile, 'a'],
    ];
    $proc = proc_open($cmd, $descriptors, $pipes, $GLOBALS['ROOT'], $env);
    if (!is_resource($proc)) {
        throw new RuntimeException('Не удалось запустить сервер: ' . implode(' ', $cmd));
    }
    $deadline = microtime(true) + 6;
    while (microtime(true) < $deadline) {
        $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if ($fp) {
            fclose($fp);
            return ['proc' => $proc, 'port' => $port, 'log' => $logFile];
        }
        usleep(100000);
    }
    throw new RuntimeException('Сервер не поднялся на порту ' . $port . '. Лог: ' . @file_get_contents($logFile));
}

function mockReset(): void
{
    Http::request('POST', $GLOBALS['MOCK'] . '/__reset', ['timeout' => 10]);
}

/** @return list<array<string, mixed>> */
function mockLog(?string $uriSuffix = null): array
{
    $file = $GLOBALS['MOCK_DIR'] . '/requests.jsonl';
    $lines = is_file($file) ? (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
    $out = [];
    foreach ($lines as $line) {
        $row = json_decode($line, true);
        if (!is_array($row)) {
            continue;
        }
        if ($uriSuffix !== null && !str_ends_with((string)($row['uri'] ?? ''), $uriSuffix)) {
            continue;
        }
        $out[] = $row;
    }
    return $out;
}

/** @return array<string, mixed> */
function lastMock(string $uriSuffix): array
{
    $rows = mockLog($uriSuffix);
    if ($rows === []) {
        throw new RuntimeException('В мок-логе нет запроса ' . $uriSuffix);
    }
    return $rows[count($rows) - 1];
}

/** @return list<string> */
function mockUploadContents(string $fileNameSuffix): array
{
    $result = [];
    foreach (glob($GLOBALS['MOCK_DIR'] . '/uploads/*-' . $fileNameSuffix) ?: [] as $file) {
        $content = file_get_contents($file);
        if (is_string($content)) {
            $result[] = $content;
        }
    }
    return $result;
}

function httpReq(string $method, string $url, array $options = []): array
{
    return Http::request($method, $url, $options + ['timeout' => 30, 'connect_timeout' => 5]);
}

// ====================================================================== start servers
echo "Поднимаем тестовые серверы…\n";
$mockPort = freePort();
$GLOBALS['MOCK_PORT'] = $mockPort;
$GLOBALS['MOCK'] = 'http://127.0.0.1:' . $mockPort;
$mockServer = startServer([PHP_BINARY, '-S', '127.0.0.1:' . $mockPort, $ROOT . '/tests/mock_server.php'], $mockPort, [
    'MOCK_STATE_DIR' => $MOCK_DIR,
], $TMP . '/mock-server.log');

$hookPort = freePort();
$GLOBALS['HOOK_BASE'] = 'http://127.0.0.1:' . $hookPort;
$GLOBALS['HOOK_SECRET'] = 'webhook-secret-123';
$GLOBALS['ASSISTANT_DATA'] = $TMP . '/assistant-data';
$hookServer = startServer([PHP_BINARY, '-S', '127.0.0.1:' . $hookPort, '-t', $ROOT . '/telegram-assistant/public'], $hookPort, [
    'AGENT_CONFIG_FILE' => $ROOT . '/telegram-assistant/config.example.php',
    'ASSISTANT_DATA_DIR' => $GLOBALS['ASSISTANT_DATA'],
    'ALLOWED_CHAT_IDS' => '777',
    'APP_TIMEZONE' => 'Europe/Moscow',
    'TELEGRAM_BOT_TOKEN' => 'TEST_TOKEN',
    'TELEGRAM_API_BASE' => $GLOBALS['MOCK'],
    'TELEGRAM_WEBHOOK_SECRET' => $GLOBALS['HOOK_SECRET'],
    'LLM_PROVIDER' => 'openai',
    'LLM_BASE_URL' => $GLOBALS['MOCK'] . '/v1',
    'LLM_API_KEY' => 'test-key',
    'LLM_MODEL' => 'mock-model',
    'LLM_VISION_MODEL' => 'mock-vision',
    'LLM_TIMEOUT' => '30',
    'WHISPER_BASE_URL' => $GLOBALS['MOCK'] . '/v1',
    'WHISPER_API_KEY' => 'test-key',
    'WHISPER_MODEL' => 'whisper-1',
    'WHISPER_LANGUAGE' => 'ru',
], $TMP . '/hook-server.log');

register_shutdown_function(static function () use ($mockServer, $hookServer): void {
    foreach ([$hookServer, $mockServer] as $server) {
        if (is_resource($server['proc'])) {
            proc_terminate($server['proc']);
            proc_close($server['proc']);
        }
    }
});

mockReset();

// ====================================================================== unit tests
echo "\nМодульные тесты:\n";

test('Env, Json, Text, Markdown', function () use ($TMP): void {
    $envFile = $TMP . '/test.env';
    file_put_contents($envFile, "AT_TEST_FOO=bar\nAT_TEST_QUOTED=\"hello world\"\nAT_TEST_COMMENT=value # comment\nexport AT_TEST_EXPORTED=1\n");
    Env::load($envFile);
    assertSame('bar', Env::get('AT_TEST_FOO'));
    assertSame('hello world', Env::get('AT_TEST_QUOTED'));
    assertSame('value', Env::get('AT_TEST_COMMENT'));
    assertSame('1', Env::get('AT_TEST_EXPORTED'));

    assertSame(['a' => 1], Json::decode("```json\n{\"a\":1,}\n```"));
    assertSame(['a' => ['b' => 2]], Json::decode('текст до {"a":{"b":2}} текст после'));
    assertThrows(static fn() => Json::decodeObject('[1,2]'), 'JSON-объект');

    assertSame('ivan-petrov-kp-2026', Text::slug('Иван Петров — КП 2026'));
    assertSame('Привет мир', Text::stripHtml('<p>Привет <b>мир</b></p><script>alert(1)</script>'));

    $html = Markdown::toHtml("# Заголовок\n\n**bold** и *it* и [ссылка](https://example.com)\n\n- один\n- два\n\n| A | B |\n| --- | --- |\n| 1 | 2 |\n\n<script>alert(1)</script>");
    assertContains('<h1>Заголовок</h1>', $html);
    assertContains('<strong>bold</strong>', $html);
    assertContains('<em>it</em>', $html);
    assertContains('<a href="https://example.com" target="_blank" rel="noopener noreferrer">ссылка</a>', $html);
    assertContains('<li>один</li>', $html);
    assertContains('<table>', $html);
    assertContains('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    assertNotContains('<script>', $html);
    assertNotContains('[ссылка](javascript:', Markdown::toHtml('[ссылка](javascript:alert(1))'));
});

test('Vcf: vCard 3.0, экранирование и свёртка строк', function (): void {
    $vcard = Vcf::build([
        'first_name' => 'Иван',
        'last_name' => 'Петров',
        'org' => 'ООО «Пример; тест»',
        'phones' => ['+7 999 123-45-67'],
        'emails' => ['ivan@example.com'],
        'note' => str_repeat('Очень длинная заметка о контакте, ', 6),
    ]);
    assertTrue(str_starts_with($vcard, "BEGIN:VCARD\r\nVERSION:3.0\r\n"));
    assertContains("N:Петров;Иван;;;\r\n", $vcard);
    assertContains("FN:Иван Петров\r\n", $vcard);
    assertContains("ORG:ООО «Пример\\; тест»\r\n", $vcard);
    assertContains("TEL;TYPE=CELL,VOICE:+7 999 123-45-67\r\n", $vcard);
    assertContains("EMAIL;TYPE=INTERNET:ivan@example.com\r\n", $vcard);
    assertTrue(str_ends_with($vcard, "END:VCARD\r\n"));
    assertContains("\r\n ", $vcard, 'длинные строки должны переноситься');
    foreach (explode("\r\n", $vcard) as $line) {
        assertTrue(strlen($line) <= 75, 'строка vCard длиннее 75 октетов: ' . strlen($line));
    }
});

test('Docx: Markdown → DOCX (кириллица, таблица, списки, форматирование)', function (): void {
    $bin = Docx::fromMarkdown(
        "# Отчёт о компании\n\n## 1. Профиль\n\nТекст **жирный** и [ссылка](https://example.com/about).\n\n- пункт первый\n- пункт второй\n\n| Год | Выручка |\n| --- | --- |\n| 2025 | 2 млрд ₽ |\n",
        'Тестовый отчёт'
    );
    assertTrue(str_starts_with($bin, 'PK'), 'DOCX должен быть zip-архивом');
    $tmp = tempnam(sys_get_temp_dir(), 'docx-test');
    assertTrue($tmp !== false);
    file_put_contents($tmp, $bin);
    $zip = new ZipArchive();
    assertSame(true, $zip->open($tmp), 'не удалось открыть DOCX как zip');
    $xml = $zip->getFromName('word/document.xml');
    $contentTypes = $zip->getFromName('[Content_Types].xml');
    $zip->close();
    @unlink($tmp);
    assertTrue(is_string($xml) && $xml !== '', 'нет word/document.xml');
    assertTrue(is_string($contentTypes) && str_contains($contentTypes, 'wordprocessingml.document.main+xml'));
    assertContains('Отчёт о компании', $xml);
    assertContains('жирный', $xml);
    assertContains('<w:b/>', $xml);
    assertContains('<w:tbl>', $xml);
    assertContains('2 млрд ₽', $xml);
    assertContains('https://example.com/about', $xml);
    $dom = new DOMDocument();
    assertTrue($dom->loadXML($xml), 'word/document.xml должен быть валидным XML');
});

test('Xlsx: Markdown-таблицы → XLSX (несколько листов, числа, стили)', function (): void {
    $bin = Xlsx::fromMarkdown(
        "## Расходы\n| Статья | Сумма, ₽ | Комментарий |\n| --- | --- | --- |\n| Аренда | 50 000 | офис |\n| Маркетинг | 12 345,50 | **онлайн** |\n| Сайт | [ссылка](https://example.com) | тест |\n\n## Итоги\n| Показатель | Значение |\n| --- | --- |\n| Всего | 62 345,50 |\n",
        'Расходы за декабрь'
    );
    assertTrue(str_starts_with($bin, 'PK'), 'XLSX должен быть zip-архивом');
    $tmp = tempnam(sys_get_temp_dir(), 'xlsx-test');
    assertTrue($tmp !== false);
    file_put_contents($tmp, $bin);
    $zip = new ZipArchive();
    assertSame(true, $zip->open($tmp), 'не удалось открыть XLSX как zip');
    $contentTypes = (string)$zip->getFromName('[Content_Types].xml');
    $workbook = (string)$zip->getFromName('xl/workbook.xml');
    $sheet1 = (string)$zip->getFromName('xl/worksheets/sheet1.xml');
    $sheet2 = (string)$zip->getFromName('xl/worksheets/sheet2.xml');
    $styles = (string)$zip->getFromName('xl/styles.xml');
    $zip->close();
    @unlink($tmp);
    assertContains('spreadsheetml.sheet.main+xml', $contentTypes);
    assertContains('spreadsheetml.worksheet+xml', $contentTypes);
    foreach (['xl/workbook.xml' => $workbook, 'xl/worksheets/sheet1.xml' => $sheet1, 'xl/worksheets/sheet2.xml' => $sheet2, 'xl/styles.xml' => $styles] as $name => $xml) {
        assertTrue($xml !== '', 'нет ' . $name);
        $dom = new DOMDocument();
        assertTrue($dom->loadXML($xml), $name . ' должен быть валидным XML');
    }
    assertContains('name="Расходы"', $workbook);
    assertContains('name="Итоги"', $workbook);
    assertContains('Аренда', $sheet1);
    assertContains('<v>50000</v>', $sheet1, 'целое число должно стать числовой ячейкой');
    assertContains('<v>12345.5</v>', $sheet1, 'дробное число должно стать числовой ячейкой');
    assertContains('ссылка (https://example.com)', $sheet1);
    assertContains('s="1"', $sheet1, 'шапка должна быть оформлена стилем');
    assertContains('<autoFilter ref="A1:C4"/>', $sheet1);
    assertContains('<v>62345.5</v>', $sheet2);

    $parsed = Xlsx::parseMarkdown("Имя;Телефон\nИван;+7 999 123-45-67");
    assertSame('Иван', $parsed[0]['rows'][1][0] ?? null);
    assertSame('+7 999 123-45-67', $parsed[0]['rows'][1][1] ?? null);
    $plain = Xlsx::parseMarkdown("просто строка\nвторая строка", 'Список');
    assertSame('просто строка', $plain[0]['rows'][0][0] ?? null);
});

test('Ics: встреча, часовой пояс, напоминание, all-day', function (): void {
    $ics = Ics::build([
        'title' => 'Встреча; тест, проверка',
        'start' => '2026-12-20 15:00',
        'end' => '2026-12-20 16:30',
        'location' => 'Москва',
        'description' => "Первая строка\nВторая строка",
        'reminder_minutes' => 30,
    ], new DateTimeZone('Europe/Moscow'));
    assertTrue(str_starts_with($ics, "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n"));
    assertContains("DTSTART:20261220T120000Z\r\n", $ics);
    assertContains("DTEND:20261220T133000Z\r\n", $ics);
    assertContains("SUMMARY:Встреча\\; тест\\, проверка\r\n", $ics);
    assertContains("DESCRIPTION:Первая строка\\nВторая строка\r\n", $ics);
    assertContains("TRIGGER:-PT30M\r\n", $ics);
    assertContains("END:VCALENDAR\r\n", $ics);
    foreach (explode("\r\n", $ics) as $line) {
        assertTrue(strlen($line) <= 75, 'строка iCalendar длиннее 75 октетов: ' . strlen($line));
    }

    $allDay = Ics::build(['title' => 'Отпуск', 'start' => '2026-12-20', 'all_day' => true], new DateTimeZone('Europe/Moscow'));
    assertContains("DTSTART;VALUE=DATE:20261220\r\n", $allDay);
    assertContains("DTEND;VALUE=DATE:20261221\r\n", $allDay);

    $ru = Ics::build(['title' => 'Тест', 'start' => '20.12.2026 15:00'], new DateTimeZone('Europe/Moscow'));
    assertContains("DTSTART:20261220T120000Z\r\n", $ru);
    assertContains("DTEND:20261220T130000Z\r\n", $ru);

    $defaultAllDay = Ics::build(['title' => 'Событие на день', 'start' => '2026-12-20'], new DateTimeZone('Europe/Moscow'));
    assertContains("DTSTART;VALUE=DATE:20261220\r\n", $defaultAllDay);
    assertThrows(static fn() => Ics::build(['title' => 'Без времени', 'start' => '2026-12-20', 'all_day' => false]), 'время начала');
});

test('UrlFetcher: защита от SSRF и resolveUrl', function (): void {
    assertThrows(static fn() => UrlFetcher::fetch('http://127.0.0.1/x'), 'приватн');
    assertThrows(static fn() => UrlFetcher::assertPublicUrl('http://localhost/x'), 'Локальные');
    assertThrows(static fn() => UrlFetcher::assertPublicUrl('file:///etc/passwd'), 'http/https');
    assertThrows(static fn() => UrlFetcher::assertPublicUrl('http://[::1]/x'), 'приватн');
    assertThrows(static fn() => UrlFetcher::assertPublicUrl('http://10.0.0.5/x'), 'приватн');
    assertThrows(static fn() => UrlFetcher::assertPublicUrl('http://example.com:8080/x'), 'порты');
    assertTrue(UrlFetcher::isPublicIp('8.8.8.8'));
    assertTrue(!UrlFetcher::isPublicIp('127.0.0.1'));
    assertTrue(!UrlFetcher::isPublicIp('100.64.0.1'));
    assertTrue(!UrlFetcher::isPublicIp('::ffff:127.0.0.1'));
    assertTrue(!UrlFetcher::isPublicIp('fc00::1'));
    assertSame('https://example.com/a/d?y=2', UrlFetcher::resolveUrl('https://example.com/a/b/c?x=1', '../d?y=2'));
    assertSame('https://other.example/x', UrlFetcher::resolveUrl('https://example.com/a', '//other.example/x'));
});

test('LlmClient: OpenAI tool-calling и Anthropic Messages (system, image, tools)', function (): void {
    mockReset();
    $llm = new LlmClient([
        'provider' => 'openai',
        'api_key' => 'test-key',
        'base_url' => $GLOBALS['MOCK'] . '/v1',
        'model' => 'mock-model',
        'temperature' => 0.2,
        'max_tokens' => 200,
        'timeout' => 20,
    ]);
    $tools = [[
        'type' => 'function',
        'function' => [
            'name' => 'create_contact',
            'description' => 'test',
            'parameters' => ['type' => 'object', 'properties' => ['first_name' => ['type' => 'string']]],
        ],
    ]];
    $res = $llm->chat([['role' => 'user', 'content' => 'Создай контакт Иван Петров']], ['tools' => $tools]);
    assertSame('create_contact', $res['tool_calls'][0]['name']);
    assertSame('Иван', $res['tool_calls'][0]['arguments']['first_name']);
    $req = json_decode((string)lastMock('/v1/chat/completions')['raw'], true);
    assertSame('auto', $req['tool_choice']);

    $anthropic = new LlmClient([
        'provider' => 'anthropic',
        'api_key' => 'test-key',
        'base_url' => $GLOBALS['MOCK'] . '/v1',
        'model' => 'claude-mock',
        'temperature' => 0.2,
        'max_tokens' => 200,
        'timeout' => 20,
    ]);
    $text = $anthropic->vision('Что на фото?', 'PNGDATA', 'image/png');
    assertSame('anthropic-ok', $text);
    $body = json_decode((string)lastMock('/v1/messages')['raw'], true);
    $blocks = $body['messages'][0]['content'];
    assertSame('Что на фото?', $blocks[0]['text']);
    assertSame('image', $blocks[1]['type']);
    assertSame('base64', $blocks[1]['source']['type']);
    assertSame('image/png', $blocks[1]['source']['media_type']);
    assertSame(base64_encode('PNGDATA'), $blocks[1]['source']['data']);

    $anthropic->chat([
        ['role' => 'system', 'content' => 'Ты ассистент'],
        ['role' => 'user', 'content' => 'Привет'],
        ['role' => 'assistant', 'content' => '', 'tool_calls' => [['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'create_contact', 'arguments' => '{"first_name":"Иван"}']]]],
        ['role' => 'tool', 'tool_call_id' => 'call_1', 'content' => '{"status":"ok"}'],
    ], ['tools' => $tools]);
    $body = json_decode((string)lastMock('/v1/messages')['raw'], true);
    assertSame('Ты ассистент', $body['system']);
    assertSame('tool_use', $body['messages'][1]['content'][0]['type']);
    assertSame('Иван', $body['messages'][1]['content'][0]['input']['first_name']);
    assertSame('tool_result', $body['messages'][2]['content'][0]['type']);
    assertSame('call_1', $body['messages'][2]['content'][0]['tool_use_id']);
    assertSame('create_contact', $body['tools'][0]['name']);
    assertSame('object', $body['tools'][0]['input_schema']['type']);
});

test('WhisperClient: multipart-запрос к /audio/transcriptions', function () use ($TMP): void {
    mockReset();
    $audio = $TMP . '/voice.oga';
    file_put_contents($audio, 'OggS-test');
    $whisper = new WhisperClient([
        'api_key' => 'test-key',
        'base_url' => $GLOBALS['MOCK'] . '/v1',
        'model' => 'whisper-1',
        'language' => 'ru',
        'timeout' => 20,
    ]);
    $text = $whisper->transcribe($audio, 'audio/ogg', 'voice.oga');
    assertSame('Создай встречу 20 декабря 2026 в 15:00 с командой', $text);
    $row = lastMock('/v1/audio/transcriptions');
    assertSame('whisper-1', $row['post']['model'] ?? null);
    assertSame('ru', $row['post']['language'] ?? null);
    assertTrue(!empty($row['files']['file']));
});

// ====================================================================== Telegram assistant E2E
echo "\nTelegram-ассистент (webhook → мок Telegram/LLM/Whisper):\n";

function sendTelegramUpdate(array $update, ?string $secret = null): array
{
    return httpReq('POST', $GLOBALS['HOOK_BASE'] . '/webhook.php', [
        'headers' => ['X-Telegram-Bot-Api-Secret-Token' => $secret ?? $GLOBALS['HOOK_SECRET'], 'Content-Type' => 'application/json'],
        'body' => json_encode($update, JSON_UNESCAPED_UNICODE),
    ]);
}

function tgUpdateText(string $text, int $chatId = 777, int $messageId = 1): array
{
    return [
        'update_id' => random_int(1, 1000000),
        'message' => [
            'message_id' => $messageId,
            'from' => ['id' => $chatId, 'is_bot' => false, 'first_name' => 'Владелец'],
            'chat' => ['id' => $chatId, 'type' => 'private', 'first_name' => 'Владелец'],
            'date' => time(),
            'text' => $text,
        ],
    ];
}

function lastTelegramText(): string
{
    $row = lastMock('/sendMessage');
    $payload = json_decode((string)$row['raw'], true);
    return (string)($payload['text'] ?? '');
}

test('Telegram: health, проверка секрета и белого списка', function (): void {
    mockReset();
    $health = httpReq('GET', $GLOBALS['HOOK_BASE'] . '/index.php');
    assertSame(200, $health['status']);
    $healthJson = json_decode($health['body'], true);
    assertSame(true, $healthJson['ok'] ?? null);

    $bad = sendTelegramUpdate(tgUpdateText('Привет'), 'wrong-secret');
    assertSame(403, $bad['status']);

    $stranger = sendTelegramUpdate(tgUpdateText('Привет', 888));
    assertSame(200, $stranger['status']);
    assertSame('ok', trim($stranger['body']));
    assertSame([], mockLog('/sendMessage'), 'сообщения из чужого чата не должны обрабатываться');
});

test('Telegram: /start, /id, /help и /cancel', function (): void {
    mockReset();
    $res = sendTelegramUpdate(tgUpdateText('/start'));
    assertSame(200, $res['status']);
    assertContains('Я — ваш личный Telegram-ассистент', lastTelegramText());

    sendTelegramUpdate(tgUpdateText('/id'));
    assertContains('chat_id: 777', lastTelegramText());

    sendTelegramUpdate(tgUpdateText('/cancel'));
    assertContains('Незавершённых черновиков нет', lastTelegramText());

    sendTelegramUpdate(tgUpdateText('/help'));
    assertContains('Сохранять контакты в .vcf', lastTelegramText());
});

test('Telegram: контакт с уточняющим вопросом → черновик → .vcf', function (): void {
    mockReset();
    $res = sendTelegramUpdate(tgUpdateText('Создай контакт Иван Петров', 777, 10));
    assertSame('ok', trim($res['body']));
    $question = lastTelegramText();
    assertContains('уточните', mb_strtolower($question, 'UTF-8'));
    assertContains('телефон', mb_strtolower($question, 'UTF-8'));
    assertSame([], mockLog('/sendDocument'), 'до уточнения файл отправляться не должен');

    $state = new State($GLOBALS['ASSISTANT_DATA'] . '/assistant.sqlite');
    $draft = $state->getDraft(777);
    assertTrue($draft !== null && $draft['kind'] === 'contact', 'черновик контакта не сохранён');
    assertSame('Иван', $draft['data']['first_name'] ?? null);

    $res2 = sendTelegramUpdate(tgUpdateText('Телефон +7 999 123-45-67', 777, 11));
    assertSame('ok', trim($res2['body']));
    $docs = mockLog('/sendDocument');
    assertSame(1, count($docs));
    $fileName = (string)($docs[0]['files']['document']['name'] ?? '');
    assertTrue(str_ends_with($fileName, '.vcf'), 'ожидался .vcf, получено: ' . $fileName);
    assertSame('777', (string)($docs[0]['post']['chat_id'] ?? ''));
    $contents = mockUploadContents($fileName);
    assertTrue($contents !== [], 'мок не сохранил отправленный .vcf');
    $vcard = $contents[count($contents) - 1];
    assertContains('FN:Иван Петров', $vcard);
    assertContains('TEL;TYPE=CELL,VOICE:+7 999 123-45-67', $vcard);
    assertContains('EMAIL;TYPE=INTERNET:ivan.petrov@example.com', $vcard);
    assertContains('ORG:ООО «Пример»', $vcard);
    $final = lastTelegramText();
    assertContains('Готово', $final);
    assertContains('vcf', $final);
    assertTrue($state->getDraft(777) === null, 'черновик должен быть очищен после сохранения');
    $files = glob($GLOBALS['ASSISTANT_DATA'] . '/users/777/contacts/*.vcf') ?: [];
    assertSame(1, count($files), 'копия .vcf должна лежать в папке пользователя');
    assertContains('FN:Иван Петров', (string)file_get_contents($files[0]));
});

test('Telegram: встреча — уточнение времени, черновик, затем .ics', function (): void {
    mockReset();
    sendTelegramUpdate(tgUpdateText('Создай встречу завтра', 777, 20));
    $question = lastTelegramText();
    assertContains('время начала', $question);
    assertSame([], mockLog('/sendDocument'));

    sendTelegramUpdate(tgUpdateText('в 15:00', 777, 21));
    $docs = mockLog('/sendDocument');
    assertSame(1, count($docs));
    $fileName = (string)($docs[0]['files']['document']['name'] ?? '');
    assertTrue(str_ends_with($fileName, '.ics'), 'ожидался .ics');
    $contents = mockUploadContents($fileName);
    assertTrue($contents !== []);
    $ics = $contents[count($contents) - 1];
    assertContains("DTSTART:20261221T120000Z\r\n", $ics, '15:00 МСК = 12:00 UTC');
    assertContains("DTEND:20261221T130000Z\r\n", $ics);
    assertContains('SUMMARY:Планёрка команды', $ics);
    assertContains('LOCATION:Переговорная «Москва»', $ics);
    assertContains('BEGIN:VALARM', $ics);
    assertContains('Готово', lastTelegramText());
    $files = glob($GLOBALS['ASSISTANT_DATA'] . '/users/777/events/*.ics') ?: [];
    assertSame(1, count($files));
    $state = new State($GLOBALS['ASSISTANT_DATA'] . '/assistant.sqlite');
    assertTrue($state->getDraft(777) === null);
});

test('Telegram: пересланный контакт сохраняется в .vcf', function (): void {
    mockReset();
    $update = [
        'update_id' => 5001,
        'message' => [
            'message_id' => 30,
            'from' => ['id' => 777, 'is_bot' => false, 'first_name' => 'Владелец'],
            'chat' => ['id' => 777, 'type' => 'private'],
            'date' => time(),
            'contact' => [
                'phone_number' => '+7 495 000-00-00',
                'first_name' => 'Сергей',
                'last_name' => 'Волков',
                'user_id' => 12345,
            ],
        ],
    ];
    $res = sendTelegramUpdate($update);
    assertSame('ok', trim($res['body']));
    $docs = mockLog('/sendDocument');
    assertSame(1, count($docs));
    $fileName = (string)($docs[0]['files']['document']['name'] ?? '');
    assertTrue(str_ends_with($fileName, '.vcf'));
    $contents = mockUploadContents($fileName);
    $vcard = $contents[count($contents) - 1] ?? '';
    assertContains('FN:Сергей Волков', $vcard);
    assertContains('TEL;TYPE=CELL,VOICE:+7 495 000-00-00', $vcard);
    assertContains('X-TELEGRAM:@sergey_volkov', $vcard, 'username из профиля Telegram должен попасть в карточку');
    assertContains('О себе: Руководитель закупок', $vcard, 'поле bio из профиля Telegram должно попасть в заметку');
    assertContains('Пересланный контакт Telegram', $vcard);
    assertContains('сохранён', lastTelegramText());
    assertSame([], mockLog('/v1/chat/completions'), 'пересланный контакт обрабатывается без LLM');
    $getChatCalls = array_values(array_filter(mockLog('/getChat'), static function (array $row): bool {
        $payload = json_decode((string)($row['raw'] ?? ''), true);
        return is_array($payload) && (string)($payload['chat_id'] ?? '') === '12345';
    }));
    assertSame(1, count($getChatCalls), 'бот должен запросить профиль пользователя через getChat');
});

test('Telegram: фото с визитки → vision → .vcf', function (): void {
    mockReset();
    $update = [
        'update_id' => 5002,
        'message' => [
            'message_id' => 40,
            'from' => ['id' => 777, 'is_bot' => false, 'first_name' => 'Владелец'],
            'chat' => ['id' => 777, 'type' => 'private'],
            'date' => time(),
            'caption' => 'Извлеки контакт с визитки в .vcf',
            'photo' => [
                ['file_id' => 'photo-small', 'width' => 90, 'height' => 60, 'file_unique_id' => 'u1'],
                ['file_id' => 'photo1', 'width' => 900, 'height' => 600, 'file_unique_id' => 'u2'],
            ],
        ],
    ];
    sendTelegramUpdate($update);
    $vision = mockLog('/v1/chat/completions');
    assertTrue(count($vision) >= 2, 'ожидались вызовы vision и оркестратора');
    $docs = mockLog('/sendDocument');
    assertSame(1, count($docs));
    $fileName = (string)($docs[0]['files']['document']['name'] ?? '');
    assertTrue(str_ends_with($fileName, '.vcf'));
    $vcard = mockUploadContents($fileName)[0] ?? '';
    assertContains('FN:Мария Соколова', $vcard);
    assertContains('ORG:Клиника «Вектор»', $vcard);
    assertContains('TEL;TYPE=CELL,VOICE:+7 495 111-22-33', $vcard);
    assertContains('EMAIL;TYPE=INTERNET:m.sokolova@vektor.example', $vcard);
    assertContains('TITLE:Директор по закупкам', $vcard);
    assertContains('URL:https://vektor.example', $vcard);
});

test('Telegram: фото — вопрос и заметка', function (): void {
    mockReset();
    $photoMessage = static function (string $caption, string $fileId): array {
        return [
            'update_id' => random_int(1, 999999),
            'message' => [
                'message_id' => random_int(100, 999),
                'from' => ['id' => 777, 'is_bot' => false, 'first_name' => 'Владелец'],
                'chat' => ['id' => 777, 'type' => 'private'],
                'date' => time(),
                'caption' => $caption,
                'photo' => [['file_id' => $fileId, 'width' => 800, 'height' => 600, 'file_unique_id' => 'u']],
            ],
        ];
    };

    sendTelegramUpdate($photoMessage('Что написано на фото?', 'photo2'));
    assertContains('На фото написано: тестовый текст.', lastTelegramText());
    assertSame([], mockLog('/sendDocument'), 'на вопрос по фото не нужно создавать файл');

    sendTelegramUpdate($photoMessage('Сохрани как заметку', 'photo3'));
    $docs = mockLog('/sendDocument');
    assertSame(1, count($docs));
    $fileName = (string)($docs[0]['files']['document']['name'] ?? '');
    assertTrue(str_ends_with($fileName, '.md'), 'ожидалась заметка .md');
    $note = mockUploadContents($fileName)[0] ?? '';
    assertContains('# Рецепт', $note);
    assertContains('Рецепт тестового блюда', $note);
    assertContains('Готово', lastTelegramText());
});

test('Telegram: голосовое → Whisper → оркестратор → .ics', function (): void {
    mockReset();
    $update = [
        'update_id' => 5003,
        'message' => [
            'message_id' => 50,
            'from' => ['id' => 777, 'is_bot' => false, 'first_name' => 'Владелец'],
            'chat' => ['id' => 777, 'type' => 'private'],
            'date' => time(),
            'voice' => ['file_id' => 'voice1', 'file_unique_id' => 'vu1', 'duration' => 3, 'mime_type' => 'audio/ogg'],
        ],
    ];
    sendTelegramUpdate($update);
    $whisper = mockLog('/v1/audio/transcriptions');
    assertSame(1, count($whisper));
    $docs = mockLog('/sendDocument');
    assertSame(1, count($docs));
    $fileName = (string)($docs[0]['files']['document']['name'] ?? '');
    assertTrue(str_ends_with($fileName, '.ics'));
    $ics = mockUploadContents($fileName)[0] ?? '';
    assertContains('SUMMARY:Планёрка команды', $ics);
    assertContains("DTSTART:20261220T120000Z\r\n", $ics);
});

test('Telegram: сводка по заказчику — уточнение, черновик и .md', function (): void {
    mockReset();
    $res = sendTelegramUpdate(tgUpdateText('Подготовь сводку по заказчику', 777, 60));
    assertSame('ok', trim($res['body']));
    $question = lastTelegramText();
    assertContains('название заказчика', $question);
    assertContains('материалы', mb_strtolower($question, 'UTF-8'));
    assertSame([], mockLog('/sendDocument'), 'до уточнения файл отправляться не должен');

    $state = new State($GLOBALS['ASSISTANT_DATA'] . '/assistant.sqlite');
    $draft = $state->getDraft(777);
    assertTrue($draft !== null && $draft['kind'] === 'summary', 'черновик сводки не сохранён');

    $res2 = sendTelegramUpdate(tgUpdateText(
        'Заказчик ООО «Ромашка». Материалы: созвонились с Иваном, нужна автоматизация поддержки, бюджет 2 млн.',
        777,
        61
    ));
    assertSame('ok', trim($res2['body']));
    $docs = mockLog('/sendDocument');
    assertSame(1, count($docs));
    $fileName = (string)($docs[0]['files']['document']['name'] ?? '');
    assertTrue(str_ends_with($fileName, '.md'), 'ожидалась сводка .md, получено: ' . $fileName);
    $contents = mockUploadContents($fileName);
    assertTrue($contents !== [], 'мок не сохранил отправленный .md');
    $md = $contents[count($contents) - 1];
    assertContains('# Сводка по заказчику: ООО «Ромашка»', $md);
    assertContains('## 7. Что уточнить на встрече', $md);
    assertContains('Проверить перед использованием', $md);
    assertContains('Готово', lastTelegramText());
    assertTrue($state->getDraft(777) === null, 'черновик должен быть очищен после сохранения сводки');

    $files = glob($GLOBALS['ASSISTANT_DATA'] . '/users/777/summaries/*.md') ?: [];
    assertSame(1, count($files), 'копия сводки должна лежать в папке пользователя');
    assertContains('Сводка по заказчику', (string)file_get_contents($files[0]));

    $foundTool = false;
    $foundPrompt = false;
    foreach (mockLog('/v1/chat/completions') as $row) {
        $req = json_decode((string)$row['raw'], true);
        $messages = is_array($req['messages'] ?? null) ? $req['messages'] : [];
        $text = json_encode($messages, JSON_UNESCAPED_UNICODE);
        if (is_string($text) && str_contains($text, 'create_customer_summary')) {
            $foundTool = true;
        }
        $first = $messages[0]['content'] ?? '';
        if (is_string($first) && str_contains($first, '# РОЛЬ') && str_contains($first, 'ООО «Ромашка»')) {
            $foundPrompt = true;
        }
    }
    assertTrue($foundTool, 'оркестратор должен вызвать create_customer_summary');
    assertTrue($foundPrompt, 'LLM должен получить промпт сводки по заказчику');
});

test('Telegram: аналитический отчёт о компании по открытым источникам → .docx', function (): void {
    mockReset();
    $res = sendTelegramUpdate(tgUpdateText('Подготовь аналитический отчёт о компании', 777, 70));
    assertSame('ok', trim($res['body']));
    $question = lastTelegramText();
    assertContains('название компании', mb_strtolower($question, 'UTF-8'));
    assertSame([], mockLog('/sendDocument'), 'до уточнения файл отправляться не должен');

    $state = new State($GLOBALS['ASSISTANT_DATA'] . '/assistant.sqlite');
    $draft = $state->getDraft(777);
    assertTrue($draft !== null && $draft['kind'] === 'report', 'черновик отчёта не сохранён');

    $res2 = sendTelegramUpdate(tgUpdateText(
        'Компания ООО «Ромашка», ЛПР — ИТ-директор, наши услуги — ИБ и облака, сайт https://romashka.example',
        777,
        71
    ));
    assertSame('ok', trim($res2['body']));
    $docs = mockLog('/sendDocument');
    assertSame(1, count($docs));
    $fileName = (string)($docs[0]['files']['document']['name'] ?? '');
    assertTrue(str_ends_with($fileName, '.docx'), 'ожидался отчёт .docx, получено: ' . $fileName);
    $contents = mockUploadContents($fileName);
    assertTrue($contents !== [], 'мок не сохранил отправленный .docx');
    $bin = $contents[count($contents) - 1];
    assertTrue(str_starts_with($bin, 'PK'), 'отправленный .docx должен быть zip-архивом');

    $tmp = tempnam(sys_get_temp_dir(), 'docx-e2e');
    assertTrue($tmp !== false);
    file_put_contents($tmp, $bin);
    $zip = new ZipArchive();
    assertSame(true, $zip->open($tmp), 'не удалось открыть отправленный .docx');
    $xml = (string)$zip->getFromName('word/document.xml');
    $zip->close();
    @unlink($tmp);
    assertContains('Аналитический отчёт о потенциальном клиенте: ООО «Ромашка»', $xml);
    assertContains('Резюме для менеджера', $xml);
    assertContains('Финансы за три последних завершённых года', $xml);
    assertContains('<w:tbl>', $xml);
    assertContains('Приложение. Ссылки из веб-поиска', $xml);
    assertContains('romashka.example/about', $xml);
    assertContains('Готово', lastTelegramText());
    assertTrue($state->getDraft(777) === null, 'черновик должен быть очищен после отчёта');
    $files = glob($GLOBALS['ASSISTANT_DATA'] . '/users/777/reports/*.docx') ?: [];
    assertSame(1, count($files), 'копия отчёта должна лежать в папке пользователя');

    $foundTool = false;
    $foundSearch = false;
    $foundFetch = false;
    $foundPrompt = false;
    foreach (mockLog('/v1/chat/completions') as $row) {
        $req = json_decode((string)$row['raw'], true);
        $raw = json_encode($req, JSON_UNESCAPED_UNICODE);
        if (is_string($raw) && str_contains($raw, 'create_company_report')) {
            $foundTool = true;
        }
        if (is_array($req['tools'] ?? null)) {
            foreach ($req['tools'] as $tool) {
                if (!is_array($tool)) {
                    continue;
                }
                if (($tool['type'] ?? '') === 'routerai:web_search') {
                    $foundSearch = true;
                }
                if (($tool['type'] ?? '') === 'routerai:web_fetch') {
                    $foundFetch = true;
                }
            }
        }
        $first = $req['messages'][0]['content'] ?? '';
        if (is_string($first) && str_contains($first, 'аналитик пресейла') && str_contains($first, 'ООО «Ромашка»')) {
            $foundPrompt = true;
        }
    }
    assertTrue($foundTool, 'оркестратор должен вызвать create_company_report');
    assertTrue($foundSearch, 'отчёт должен запрашиваться с обязательным веб-поиском routerai:web_search');
    assertTrue($foundFetch, 'указанный сайт должен читаться через routerai:web_fetch');
    assertTrue($foundPrompt, 'LLM должен получить промпт аналитика пресейла');
});

test('Telegram: поиск в интернете → ответ со ссылками через routerai:web_search', function (): void {
    mockReset();
    $res = sendTelegramUpdate(tgUpdateText('Найди в интернете курс доллара на сегодня', 777, 80));
    assertSame('ok', trim($res['body']));
    $reply = lastTelegramText();
    assertContains('82,5', $reply, 'пользователь должен получить ответ поиска, а не пересказ оркестратора');
    assertContains('Источники:', $reply);
    assertContains('https://example.org/dollar', $reply);
    assertContains('https://example.org/cb', $reply);
    assertSame([], mockLog('/sendDocument'), 'обычный поиск не создаёт файл');

    $foundSearchTool = false;
    $foundPrompt = false;
    foreach (mockLog('/v1/chat/completions') as $row) {
        $req = json_decode((string)$row['raw'], true);
        foreach (($req['tools'] ?? []) as $tool) {
            if (is_array($tool) && ($tool['type'] ?? '') === 'routerai:web_search') {
                $foundSearchTool = true;
                $params = is_array($tool['parameters'] ?? null) ? $tool['parameters'] : [];
                assertTrue(($params['engine'] ?? '') === 'exa', 'поиск должен идти через движок exa');
                assertTrue((int)($params['max_results'] ?? 0) >= 3, 'нужно запрашивать несколько результатов');
            }
        }
        $system = (string)($req['messages'][0]['content'] ?? '');
        if (str_contains($system, 'поисковый агент') && str_contains($system, 'курс доллара')) {
            $foundPrompt = true;
        }
    }
    assertTrue($foundSearchTool, 'LLM должен получить server-tool routerai:web_search');
    assertTrue($foundPrompt, 'LLM должен получить промпт веб-поиска с запросом пользователя');
});

test('Telegram: поиск + документ Word за один запрос', function (): void {
    mockReset();
    sendTelegramUpdate(tgUpdateText('Найди в интернете курс доллара и сделай документ Word', 777, 81));
    $docs = mockLog('/sendDocument');
    assertSame(1, count($docs), 'должен прийти один документ .docx');
    $fileName = (string)($docs[0]['files']['document']['name'] ?? '');
    assertTrue(str_ends_with($fileName, '.docx'), 'ожидался .docx, получено: ' . $fileName);
    $bin = mockUploadContents($fileName)[0] ?? '';
    assertTrue(str_starts_with($bin, 'PK'), 'отправленный .docx должен быть zip-архивом');
    $tmp = tempnam(sys_get_temp_dir(), 'docx-search');
    assertTrue($tmp !== false);
    file_put_contents($tmp, $bin);
    $zip = new ZipArchive();
    assertSame(true, $zip->open($tmp), 'не удалось открыть .docx');
    $xml = (string)$zip->getFromName('word/document.xml');
    $zip->close();
    @unlink($tmp);
    assertContains('Курс доллара', $xml);
    assertContains('82,5', $xml);
    assertContains('https://example.org/dollar', $xml);
    assertContains('Готово', lastTelegramText());
    assertContains('docx', lastTelegramText());
});

test('Telegram: документ Word — уточнение содержания, черновик и .docx', function (): void {
    mockReset();
    $res = sendTelegramUpdate(tgUpdateText('Сделай документ Word без содержания', 777, 82));
    assertSame('ok', trim($res['body']));
    $question = lastTelegramText();
    assertContains('документе Word', $question);
    assertContains('Письмо клиенту', $question);
    assertSame([], mockLog('/sendDocument'), 'до уточнения файл отправляться не должен');

    $state = new State($GLOBALS['ASSISTANT_DATA'] . '/assistant.sqlite');
    $draft = $state->getDraft(777);
    assertTrue($draft !== null && $draft['kind'] === 'document', 'черновик документа не сохранён');
    assertSame('docx', $draft['data']['format'] ?? null);

    $res2 = sendTelegramUpdate(tgUpdateText('Тема: письмо клиенту, коротко', 777, 83));
    assertSame('ok', trim($res2['body']));
    $docs = mockLog('/sendDocument');
    assertSame(1, count($docs));
    $fileName = (string)($docs[0]['files']['document']['name'] ?? '');
    assertTrue(str_ends_with($fileName, '.docx'), 'ожидался .docx, получено: ' . $fileName);
    $bin = mockUploadContents($fileName)[0] ?? '';
    $tmp = tempnam(sys_get_temp_dir(), 'docx-e2e-2');
    assertTrue($tmp !== false);
    file_put_contents($tmp, $bin);
    $zip = new ZipArchive();
    assertSame(true, $zip->open($tmp), 'не удалось открыть отправленный .docx');
    $xml = (string)$zip->getFromName('word/document.xml');
    $zip->close();
    @unlink($tmp);
    assertContains('Письмо клиенту', $xml);
    assertContains('Уважаемый Иван', $xml);
    assertContains('Согласовать пилот', $xml);
    assertContains('Готово', lastTelegramText());
    assertContains('docx', lastTelegramText());
    assertTrue($state->getDraft(777) === null, 'черновик должен быть очищен после создания документа');
    $files = glob($GLOBALS['ASSISTANT_DATA'] . '/users/777/documents/pismo-klientu-*.docx') ?: [];
    assertSame(1, count($files), 'копия .docx должна лежать в папке пользователя');
});

test('Telegram: таблица Excel (xls → .xlsx) — несколько листов и числовые ячейки', function (): void {
    mockReset();
    $res = sendTelegramUpdate(tgUpdateText('Сделай таблицу xls по расходам проекта', 777, 84));
    assertSame('ok', trim($res['body']));
    $docs = mockLog('/sendDocument');
    assertSame(1, count($docs), 'должен прийти один файл таблицы');
    $fileName = (string)($docs[0]['files']['document']['name'] ?? '');
    assertTrue(str_ends_with($fileName, '.xlsx'), 'для Excel должен создаваться современный .xlsx, получено: ' . $fileName);
    $bin = mockUploadContents($fileName)[0] ?? '';
    assertTrue(str_starts_with($bin, 'PK'), 'отправленный .xlsx должен быть zip-архивом');
    $tmp = tempnam(sys_get_temp_dir(), 'xlsx-e2e');
    assertTrue($tmp !== false);
    file_put_contents($tmp, $bin);
    $zip = new ZipArchive();
    assertSame(true, $zip->open($tmp), 'не удалось открыть отправленный .xlsx');
    $workbook = (string)$zip->getFromName('xl/workbook.xml');
    $sheet1 = (string)$zip->getFromName('xl/worksheets/sheet1.xml');
    $sheet2 = (string)$zip->getFromName('xl/worksheets/sheet2.xml');
    $zip->close();
    @unlink($tmp);
    assertContains('name="Расходы"', $workbook);
    assertContains('name="Итоги"', $workbook);
    assertContains('Аренда', $sheet1);
    assertContains('<v>50000</v>', $sheet1);
    assertContains('<v>120000</v>', $sheet1);
    assertContains('<v>30000.5</v>', $sheet1);
    assertContains('<v>200000.5</v>', $sheet2);
    $final = lastTelegramText();
    assertContains('Расходы проекта', $final);
    assertContains('xlsx', $final);
    $files = glob($GLOBALS['ASSISTANT_DATA'] . '/users/777/documents/*.xlsx') ?: [];
    assertSame(1, count($files), 'копия .xlsx должна лежать в папке пользователя');
});

// ====================================================================== summary
echo "\nИтого: {$passed} успешно, {$failed} с ошибками.\n";
if ($failed > 0) {
    echo "Ошибки:\n";
    foreach ($failures as $failure) {
        echo "  - {$failure}\n";
    }
}
exit($failed > 0 ? 1 : 0);
