<?php

declare(strict_types=1);

namespace TelegramAssistant;

use DateTimeZone;
use Shared\Docx;
use Shared\Filesystem;
use Shared\Ics;
use Shared\LlmClient;
use Shared\Logger;
use Shared\Prompt;
use Shared\TelegramClient;
use Shared\Text;
use Shared\Vcf;
use Shared\Xlsx;

/**
 * Инструменты оркестратора. PHP валидирует аргументы, хранит незавершённые
 * черновики и только потом исполняет действие (создаёт файл и отправляет его).
 */
final class Tools
{
    private TelegramClient $telegram;
    private State $state;
    private Logger $logger;
    private LlmClient $llm;
    private string $usersDir;
    private string $promptsDir;
    private array $summaryConfig;
    private array $reportConfig;
    private array $searchConfig;
    private DateTimeZone $timezone;

    public function __construct(array $config, TelegramClient $telegram, State $state, Logger $logger, LlmClient $llm)
    {
        $this->telegram = $telegram;
        $this->state = $state;
        $this->logger = $logger;
        $this->llm = $llm;
        $this->usersDir = rtrim((string)$config['storage']['users_dir'], '/');
        $this->promptsDir = rtrim((string)($config['prompts_dir'] ?? (__DIR__ . '/../prompts')), '/');
        $this->summaryConfig = is_array($config['summary'] ?? null) ? $config['summary'] : [];
        $this->reportConfig = is_array($config['report'] ?? null) ? $config['report'] : [];
        $this->searchConfig = is_array($config['search'] ?? null) ? $config['search'] : [];
        $this->timezone = new DateTimeZone((string)($config['timezone'] ?? 'Europe/Moscow'));
    }

    /** @return list<array<string, mixed>> */
    public function definitions(): array
    {
        return [
            [
                'type' => 'function',
                'function' => [
                    'name' => 'create_contact',
                    'description' => 'Создать контакт: сохранить .vcf на сервере и отправить файл пользователю в Telegram. Если обязательных полей не хватает, PHP сам задаст уточняющий вопрос и сохранит черновик — просто передай все известные поля.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'first_name' => ['type' => 'string', 'description' => 'Имя человека'],
                            'last_name' => ['type' => 'string', 'description' => 'Фамилия'],
                            'org' => ['type' => 'string', 'description' => 'Организация'],
                            'title' => ['type' => 'string', 'description' => 'Должность'],
                            'phones' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Телефоны списком'],
                            'emails' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Email списком'],
                            'website' => ['type' => 'string', 'description' => 'Сайт'],
                            'address' => ['type' => 'string', 'description' => 'Адрес'],
                            'telegram' => ['type' => 'string', 'description' => 'Telegram-username или ссылка'],
                            'note' => ['type' => 'string', 'description' => 'Заметка о контакте'],
                        ],
                        'required' => [],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'create_event',
                    'description' => 'Создать встречу: сохранить .ics на сервере и отправить файл пользователю в Telegram. Даты и время передавай в формате ISO или «ДД.ММ.ГГГГ ЧЧ:ММ» по местному времени пользователя. Если данных не хватает, PHP задаст уточняющий вопрос.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'title' => ['type' => 'string', 'description' => 'Название встречи'],
                            'start' => ['type' => 'string', 'description' => 'Дата и время начала, например 2026-12-20 15:00'],
                            'end' => ['type' => 'string', 'description' => 'Дата и время окончания (необязательно, по умолчанию +1 час)'],
                            'all_day' => ['type' => 'boolean', 'description' => 'Событие на весь день (тогда start и end — даты YYYY-MM-DD)'],
                            'location' => ['type' => 'string', 'description' => 'Место или ссылка на созвон'],
                            'description' => ['type' => 'string', 'description' => 'Описание встречи'],
                            'reminder_minutes' => ['type' => 'integer', 'description' => 'За сколько минут напомнить (по умолчанию 15; 0 — без напоминания)'],
                        ],
                        'required' => [],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'web_search',
                    'description' => 'Найти актуальную информацию в интернете по запросу пользователя: новости, курсы валют, цены, погода, события, версии продуктов, проверка фактов, любые сведения из открытых источников. Возвращает готовый ответ со ссылками на источники. Вызывай всегда, когда пользователь просит найти/узнать/проверить информацию в интернете или когда ответ зависит от свежих данных.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'query' => ['type' => 'string', 'description' => 'Поисковый запрос на русском: что именно найти. Сделай его конкретным, сохранив все детали пользователя (город, дату, компанию, валюту и т. п.).'],
                        ],
                        'required' => ['query'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'create_document',
                    'description' => 'Создать документ Word (.docx) или таблицу Excel (.xlsx) и отправить файлом в Telegram. Для docx content — готовый документ в Markdown: заголовок #, разделы ##, абзацы, списки, таблицы, **жирный**. Для xlsx content — одна или несколько Markdown-таблиц; первая строка таблицы — названия колонок, перед таблицей можно указать заголовок ## Название листа; числа пиши без символов валют (валюту укажи в заголовке колонки). Если пользователь просит .xls — используй format=xlsx. Если не хватает содержания, всё равно вызови инструмент с тем, что есть: PHP сохранит черновик и задаст уточняющий вопрос.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'format' => ['type' => 'string', 'enum' => ['docx', 'xlsx', 'xls'], 'description' => 'Формат: docx — документ Word; xlsx или xls — таблица Excel (будет создан современный .xlsx).'],
                            'title' => ['type' => 'string', 'description' => 'Название документа или таблицы (также станет именем файла и заголовком)'],
                            'content' => ['type' => 'string', 'description' => 'Содержимое: для docx — полный текст в Markdown; для xlsx — Markdown-таблица или несколько таблиц с заголовками ## Название листа. Используй данные пользователя без искажений; если данных не хватает, не выдумывай их.'],
                        ],
                        'required' => ['format'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'save_note',
                    'description' => 'Сохранить заметку в Markdown-файл на сервере и отправить файл пользователю.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'title' => ['type' => 'string', 'description' => 'Заголовок заметки'],
                            'content' => ['type' => 'string', 'description' => 'Текст заметки'],
                        ],
                        'required' => [],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'create_customer_summary',
                    'description' => 'Подготовить сводку по заказчику (досье/brief перед встречей или следующим контактом) в Markdown: факты, задачи и боли, лица, история, риски, вопросы на встречу. Сохраняет .md на сервере и отправляет файл пользователю в Telegram. Передай название заказчика и все известные материалы: заметки, переписку, расшифровку звонка, требования, ссылки. Если не хватает названия или материалов, PHP сохранит черновик и задаст уточняющий вопрос.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'customer' => ['type' => 'string', 'description' => 'Название заказчика или компании'],
                            'materials' => ['type' => 'string', 'description' => 'Все известные материалы о заказчике: заметки, переписка, расшифровка звонка, требования, факты, ссылки. Передавай как есть, не сокращай и не пересказывай.'],
                            'purpose' => ['type' => 'string', 'description' => 'Цель сводки, например «подготовка к встрече» или «подготовка к коммерческому предложению»'],
                            'our_offer' => ['type' => 'string', 'description' => 'Что мы предлагаем заказчику (необязательно)'],
                        ],
                        'required' => [],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'create_company_report',
                    'description' => 'Подготовить аналитический отчёт о потенциальном клиенте по открытой информации из интернета (веб-поиск обязателен): профиль, финансы, ИТ-ландшафт, ЛПР, триггеры, карта возможностей, риски и вопросы на встречу. Сохраняет отчёт в .docx и отправляет файл в Telegram. Укажи компанию, ЛПР, наши услуги и дополнительные вводные, если они известны. Если название компании не указано, PHP сохранит черновик и задаст уточняющий вопрос.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'company' => ['type' => 'string', 'description' => 'Название компании-заказчика'],
                            'decision_maker' => ['type' => 'string', 'description' => 'ЛПР: имя и должность или функциональное направление (если известно)'],
                            'our_services' => ['type' => 'string', 'description' => 'Что мы можем предложить: инфраструктура, ИБ, импортозамещение, данные и ИИ, облака и т. п.'],
                            'details' => ['type' => 'string', 'description' => 'Дополнительные вводные: сайт, ИНН, город, отрасль, ссылки, контекст встречи.'],
                            'website' => ['type' => 'string', 'description' => 'Сайт компании или ссылка на страницу о компании (необязательно)'],
                        ],
                        'required' => [],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'ask_user',
                    'description' => 'Задать пользователю уточняющий вопрос. Если вопрос относится к незавершённому контакту, встрече, заметке, документу, сводке по заказчику или отчёту о компании, передай draft_kind и уже известные поля в draft — они сохранятся до следующего ответа пользователя.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'question' => ['type' => 'string', 'description' => 'Короткий уточняющий вопрос на русском'],
                            'draft_kind' => ['type' => 'string', 'enum' => ['contact', 'event', 'note', 'document', 'summary', 'report', 'none'], 'description' => 'Тип черновика; none — вопрос без черновика'],
                            'draft' => ['type' => 'object', 'description' => 'Известные поля черновика'],
                        ],
                        'required' => ['question'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'cancel_draft',
                    'description' => 'Отменить текущий незавершённый черновик контакта, встречи, заметки, документа, сводки по заказчику или отчёта о компании.',
                    'parameters' => ['type' => 'object', 'properties' => new \stdClass()],
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function execute(string $name, array $args, int $chatId, bool $useDraft = true): array
    {
        if (!in_array($name, ['create_contact', 'create_event', 'web_search', 'create_document', 'save_note', 'create_customer_summary', 'create_company_report', 'ask_user', 'cancel_draft'], true)) {
            return ['status' => 'error', 'message' => 'Неизвестный инструмент: ' . $name];
        }
        try {
            return match ($name) {
                'create_contact' => $this->createContact($args, $chatId, $useDraft),
                'create_event' => $this->createEvent($args, $chatId, $useDraft),
                'web_search' => $this->webSearch($args, $chatId),
                'create_document' => $this->createDocument($args, $chatId, $useDraft),
                'save_note' => $this->saveNote($args, $chatId, $useDraft),
                'create_customer_summary' => $this->createCustomerSummary($args, $chatId, $useDraft),
                'create_company_report' => $this->createCompanyReport($args, $chatId, $useDraft),
                'ask_user' => $this->askUser($args, $chatId),
                'cancel_draft' => $this->cancelDraft($chatId),
            };
        } catch (\Throwable $e) {
            $this->logger->error('Ошибка инструмента ' . $name, [
                'chat_id' => $chatId,
                'error' => $e->getMessage(),
            ]);
            return ['status' => 'error', 'message' => 'Не удалось выполнить действие: ' . Text::truncate($e->getMessage(), 200)];
        }
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function createContact(array $args, int $chatId, bool $useDraft): array
    {
        $data = $this->normalizeContact($args);
        if ($useDraft) {
            $data = $this->mergeDraft('contact', $data, $chatId);
        }

        $nameLabel = trim(($data['first_name'] ?? '') . ' ' . ($data['last_name'] ?? ''));
        if ($nameLabel === '') {
            $nameLabel = (string)($data['org'] ?? '');
        }
        $hasName = $nameLabel !== '';
        $hasChannel = ($data['phones'] ?? []) !== [] || ($data['emails'] ?? []) !== []
            || ($data['website'] ?? '') !== '' || ($data['telegram'] ?? '') !== ''
            || ($data['address'] ?? '') !== '';

        if (!$hasName || !$hasChannel) {
            $parts = [];
            if (!$hasName && !$hasChannel) {
                $question = 'Чтобы сохранить контакт, уточните, пожалуйста, имя (или название организации) и способ связи: телефон, email, Telegram или сайт.';
            } elseif (!$hasName) {
                $question = 'Уточните, пожалуйста, имя или название организации для контакта.';
            } else {
                $question = 'Уточните, пожалуйста, телефон, email, Telegram или сайт для контакта «' . $nameLabel . '».';
            }
            return $this->needsClarification($chatId, 'contact', $data, $question);
        }

        $vcard = Vcf::build($data);
        $dir = $this->usersDir . '/' . $chatId . '/contacts';
        $path = Filesystem::uniquePath($dir, Vcf::defaultFilename($data) . '-' . date('Ymd-His'), 'vcf');
        Filesystem::atomicWrite($path, $vcard, 0600);
        if ($useDraft) {
            $this->state->clearDraft($chatId);
        }
        $fn = $nameLabel !== '' ? $nameLabel : ($data['org'] ?? 'Контакт');
        $delivered = $this->deliverFile($chatId, $path, 'Контакт: ' . $fn);
        $message = $delivered
            ? 'Контакт «' . $fn . '» сохранён и отправлен файлом .vcf.'
            : 'Контакт «' . $fn . '» сохранён на сервере, но отправить файл в Telegram сейчас не удалось.';
        return [
            'status' => 'ok',
            'message' => $message,
            'file' => 'contacts/' . basename($path),
            'delivered' => $delivered,
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function createEvent(array $args, int $chatId, bool $useDraft): array
    {
        $data = $this->normalizeEvent($args);
        if ($useDraft) {
            $data = $this->mergeDraft('event', $data, $chatId);
        }
        if (!isset($data['reminder_minutes']) || $data['reminder_minutes'] === null) {
            $data['reminder_minutes'] = 15;
        }

        $missing = [];
        if (($data['title'] ?? '') === '') {
            $missing[] = 'название';
        }
        if (($data['start'] ?? '') === '') {
            $missing[] = 'дату и время начала';
        }
        if ($missing !== []) {
            $question = 'Чтобы создать встречу, уточните, пожалуйста: ' . implode(' и ', $missing) . '.';
            return $this->needsClarification($chatId, 'event', $data, $question);
        }

        try {
            $ics = Ics::build([
                'title' => $data['title'],
                'start' => $data['start'],
                'end' => $data['end'] ?? '',
                'all_day' => (bool)($data['all_day'] ?? false),
                'location' => $data['location'] ?? '',
                'description' => $data['description'] ?? '',
                'reminder_minutes' => (int)$data['reminder_minutes'],
            ], $this->timezone);
        } catch (\InvalidArgumentException $e) {
            $raw = $e->getMessage();
            if (str_contains($raw, 'время начала')) {
                $question = 'Укажите, пожалуйста, время начала встречи (например: 20.12.2026 15:00).';
            } elseif (str_contains($raw, 'позже времени начала')) {
                $question = 'Время окончания должно быть позже времени начала. Уточните, пожалуйста, время окончания.';
            } elseif (str_contains($raw, 'раньше даты начала')) {
                $question = 'Дата окончания не может быть раньше даты начала. Уточните, пожалуйста, дату окончания.';
            } elseif (str_contains($raw, 'разобрать дату')) {
                $question = 'Не удалось разобрать дату или время. Укажите, пожалуйста, в формате «ДД.ММ.ГГГГ ЧЧ:ММ», например 20.12.2026 15:00.';
            } else {
                $question = 'Уточните, пожалуйста, дату и время встречи: ' . $raw . '.';
            }
            return $this->needsClarification($chatId, 'event', $data, $question);
        }

        $dir = $this->usersDir . '/' . $chatId . '/events';
        $base = Text::slug((string)$data['title'], 'event', 40) . '-' . date('Ymd-His');
        $path = Filesystem::uniquePath($dir, $base, 'ics');
        Filesystem::atomicWrite($path, $ics, 0600);
        if ($useDraft) {
            $this->state->clearDraft($chatId);
        }
        $delivered = $this->deliverFile($chatId, $path, 'Встреча: ' . $data['title']);
        $message = $delivered
            ? 'Встреча «' . $data['title'] . '» сохранена и отправлена файлом .ics.'
            : 'Встреча «' . $data['title'] . '» сохранена на сервере, но отправить файл в Telegram сейчас не удалось.';
        return [
            'status' => 'ok',
            'message' => $message,
            'file' => 'events/' . basename($path),
            'delivered' => $delivered,
        ];
    }

    /**
     * Документ Word (.docx) или таблица Excel (.xlsx) по содержанию от оркестратора.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function createDocument(array $args, int $chatId, bool $useDraft): array
    {
        $data = $this->normalizeDocument($args);
        if ($useDraft) {
            $data = $this->mergeDraft('document', $data, $chatId);
        }
        $format = (string)($data['format'] ?? '');
        $title = trim((string)($data['title'] ?? ''));
        $content = trim((string)($data['content'] ?? ''));

        if (!in_array($format, ['docx', 'xlsx'], true)) {
            $question = 'Уточните, пожалуйста, формат: документ Word (.docx) или таблица Excel (.xlsx)?';
            return $this->needsClarification($chatId, 'document', $data, $question);
        }
        if ($content === '') {
            if ($format === 'docx') {
                $question = 'Что должно быть в документе Word' . ($title !== '' ? ' «' . $title . '»' : '')
                    . '? Напишите тему и основные пункты или пришлите готовый текст.';
            } else {
                $question = 'Какие данные и колонки должны быть в таблице Excel' . ($title !== '' ? ' «' . $title . '»' : '')
                    . '? Напишите списком (например, «товар — количество — цена») или пришлите готовую таблицу.';
            }
            return $this->needsClarification($chatId, 'document', $data, $question);
        }

        if ($format === 'docx') {
            $markdown = $this->cleanMarkdown($content);
            if ($markdown === '') {
                return $this->needsClarification($chatId, 'document', $data, 'Пришлите, пожалуйста, текст документа Word.');
            }
            if (preg_match('/^#\s+(.+)$/mu', $markdown, $m)) {
                if ($title === '') {
                    $title = trim($m[1]);
                }
            }
            if ($title === '') {
                $title = 'Документ';
            }
            if (!preg_match('/^#\s+\S/u', $markdown)) {
                $markdown = '# ' . $title . "\n\n" . $markdown;
            }
            $binary = Docx::fromMarkdown($markdown, $title);
            $ext = 'docx';
            $label = 'Документ Word';
            $noun = 'Документ';
            $done = 'сохранён и отправлен файлом .docx (Word)';
            $notDelivered = 'сохранён на сервере, но отправить файл в Telegram сейчас не удалось';
        } else {
            if ($title === '') {
                $title = 'Таблица';
            }
            $binary = Xlsx::fromMarkdown($content, $title);
            $ext = 'xlsx';
            $label = 'Таблица Excel';
            $noun = 'Таблица';
            $done = 'сохранена и отправлена файлом .xlsx (Excel)';
            $notDelivered = 'сохранена на сервере, но отправить файл в Telegram сейчас не удалось';
        }

        $dir = $this->usersDir . '/' . $chatId . '/documents';
        $base = Text::slug($title, $format, 40) . '-' . date('Ymd-His');
        $path = Filesystem::uniquePath($dir, $base, $ext);
        Filesystem::atomicWrite($path, $binary, 0600);
        if ($useDraft) {
            $this->state->clearDraft($chatId);
        }
        $delivered = $this->deliverFile($chatId, $path, $label . ': ' . Text::truncate($title, 120));
        return [
            'status' => 'ok',
            'message' => $delivered
                ? $noun . ' «' . $title . '» ' . $done . '.'
                : $noun . ' «' . $title . '» ' . $notDelivered . '.',
            'file' => 'documents/' . basename($path),
            'delivered' => $delivered,
        ];
    }

    /**
     * Веб-поиск по запросу через server-tool RouterAI. Возвращает готовый ответ
     * со ссылками; оркестратор отдаёт его пользователю дословно.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function webSearch(array $args, int $chatId): array
    {
        $query = Text::truncate($this->strArg($args, 'query'), 1000);
        if ($query === '') {
            $question = 'Что именно найти в интернете? Напишите запрос.';
            return ['status' => 'needs_clarification', 'question' => $question, '_forced_reply' => $question];
        }
        try {
            $result = $this->runWebSearch($query, $chatId);
        } catch (\Throwable $e) {
            $this->logger->error('Ошибка веб-поиска', [
                'chat_id' => $chatId,
                'error' => Text::truncate($e->getMessage(), 500),
            ]);
            return [
                'status' => 'error',
                'message' => 'Не удалось найти информацию в интернете: ' . Text::truncate($e->getMessage(), 200)
                    . '. Попробуйте переформулировать запрос или повторить позже.',
            ];
        }
        $this->logger->info('Веб-поиск выполнен', [
            'chat_id' => $chatId,
            'sources' => count($result['sources']),
        ]);
        return [
            'status' => 'ok',
            'message' => 'Поиск выполнен, ответ готов.',
            'reply' => $result['reply'],
            'sources' => array_keys($result['sources']),
            '_prefer_reply' => $result['reply'],
        ];
    }

    /**
     * @return array{reply: string, sources: array<string, string>}
     */
    private function runWebSearch(string $query, int $chatId): array
    {
        $promptFile = $this->promptsDir . '/web-search.md';
        $system = Prompt::render($promptFile, [
            'query' => $query,
            'now' => date('d.m.Y H:i'),
            'timezone' => $this->timezone->getName(),
        ]);

        $maxResults = max(3, min(10, (int)($this->searchConfig['max_results'] ?? 5)));
        $maxChars = max(1000, min(20000, (int)($this->searchConfig['max_chars'] ?? 4000)));
        $maxTokens = max(800, min(6000, (int)($this->searchConfig['max_tokens'] ?? 3000)));
        $timeout = max(30, min(240, (int)($this->searchConfig['timeout'] ?? 120)));
        $reasoningEffort = trim((string)($this->searchConfig['reasoning_effort'] ?? 'low'));

        $tools = [[
            'type' => 'routerai:web_search',
            'parameters' => [
                'engine' => 'exa',
                'max_results' => $maxResults,
                'max_characters' => $maxChars,
                'search_context_size' => 'medium',
            ],
        ]];
        $urls = Text::extractUrls($query);
        if ($urls !== []) {
            $tools[] = [
                'type' => 'routerai:web_fetch',
                'parameters' => [
                    'urls' => array_slice($urls, 0, 3),
                    'max_content_tokens' => 6000,
                    'max_uses' => 3,
                ],
            ];
        }

        $messages = [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => 'Найди в интернете и ответь на запрос: ' . $query],
        ];
        $options = [
            'tools' => $tools,
            'temperature' => 0.2,
            'max_tokens' => $maxTokens,
            'timeout' => $timeout,
        ];
        if ($reasoningEffort !== '') {
            $options['reasoning_effort'] = $reasoningEffort;
        }
        $response = $this->llm->chat($messages, $options);
        $raw = trim((string)($response['content'] ?? ''));
        if (($raw === '' || (($response['finish_reason'] ?? null) === 'length')) && $maxTokens < 6000) {
            $options['max_tokens'] = min(6000, $maxTokens + 2000);
            $this->logger->info('Повтор веб-поиска с увеличенным лимитом токенов', [
                'chat_id' => $chatId,
                'max_tokens' => $options['max_tokens'],
                'finish_reason' => $response['finish_reason'] ?? null,
            ]);
            $response = $this->llm->chat($messages, $options);
            $raw = trim((string)($response['content'] ?? ''));
        }
        if (preg_match('/^NO_SEARCH:\s*(.*)$/su', $raw, $m)) {
            $reason = trim($m[1]);
            throw new \RuntimeException('веб-поиск недоступен' . ($reason !== '' ? ': ' . Text::truncate($reason, 160) : ''));
        }
        $answer = $this->cleanMarkdown($raw);
        if (preg_match('/^CLARIFY:\s*(.+)$/su', $answer, $m)) {
            return ['reply' => trim($m[1]), 'sources' => []];
        }
        if ($answer === '') {
            throw new \RuntimeException('поиск не вернул ответ');
        }

        $sources = $this->extractAnnotationSources(is_array($response['annotations'] ?? null) ? $response['annotations'] : []);
        $reply = $answer;
        if ($sources !== []) {
            $reply .= "\n\nИсточники:";
            $n = 1;
            foreach ($sources as $url => $title) {
                $reply .= "\n" . $n . '. [' . $title . '](' . $url . ')';
                $n++;
            }
        }
        return ['reply' => $reply, 'sources' => $sources];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function saveNote(array $args, int $chatId, bool $useDraft): array
    {
        $data = $this->normalizeNote($args);
        if ($useDraft) {
            $data = $this->mergeDraft('note', $data, $chatId);
        }
        $content = trim((string)($data['content'] ?? ''));
        if ($content === '') {
            return $this->needsClarification($chatId, 'note', $data, 'Что записать в заметку? Пришлите текст или фото с подписью.');
        }
        $title = trim((string)($data['title'] ?? ''));
        if ($title === '') {
            $firstLine = trim(strtok($content, "\n") ?: 'Заметка');
            $title = Text::truncate($firstLine, 60);
        }
        $markdown = '# ' . $title . "\n\n" . $content . "\n";
        $dir = $this->usersDir . '/' . $chatId . '/notes';
        $path = Filesystem::uniquePath($dir, Text::slug($title, 'note', 40) . '-' . date('Ymd-His'), 'md');
        Filesystem::atomicWrite($path, $markdown, 0600);
        if ($useDraft) {
            $this->state->clearDraft($chatId);
        }
        $delivered = $this->deliverFile($chatId, $path, 'Заметка: ' . $title);
        return [
            'status' => 'ok',
            'message' => $delivered
                ? 'Заметка «' . $title . '» сохранена и отправлена файлом .md.'
                : 'Заметка «' . $title . '» сохранена на сервере, но отправить файл в Telegram сейчас не удалось.',
            'file' => 'notes/' . basename($path),
            'delivered' => $delivered,
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function createCustomerSummary(array $args, int $chatId, bool $useDraft): array
    {
        $data = $this->normalizeSummary($args);
        if ($useDraft) {
            $data = $this->mergeDraft('summary', $data, $chatId);
        }

        $customer = trim((string)($data['customer'] ?? ''));
        $materials = trim((string)($data['materials'] ?? ''));
        if ($customer === '' && $materials === '') {
            return $this->needsClarification(
                $chatId,
                'summary',
                $data,
                'Чтобы подготовить сводку по заказчику, напишите название заказчика и пришлите материалы: заметки, переписку, требования или факты о нём.'
            );
        }
        if ($customer === '') {
            return $this->needsClarification($chatId, 'summary', $data, 'Уточните, пожалуйста, название заказчика для сводки.');
        }
        if ($materials === '') {
            return $this->needsClarification(
                $chatId,
                'summary',
                $data,
                'Пришлите, пожалуйста, материалы по заказчику «' . $customer . '»: заметки, переписку, требования или факты — из чего собрать сводку.'
            );
        }

        $purpose = trim((string)($data['purpose'] ?? ''));
        if ($purpose === '') {
            $purpose = 'подготовка к встрече и переговорам';
        }
        $ourOffer = trim((string)($data['our_offer'] ?? ''));
        $promptFile = $this->promptsDir . '/customer-summary.md';
        $system = Prompt::render($promptFile, [
            'customer' => $customer,
            'purpose' => $purpose,
            'our_offer' => $ourOffer !== '' ? $ourOffer : 'не указано',
            'materials' => $materials,
            'now' => date('d.m.Y'),
            'timezone' => $this->timezone->getName(),
        ]);

        $maxTokens = max(800, min(6000, (int)($this->summaryConfig['max_tokens'] ?? 2500)));
        $temperature = (float)($this->summaryConfig['temperature'] ?? 0.2);
        $response = $this->llm->chat([
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => 'Подготовь сводку по заказчику «' . $customer . '» по материалам из системной инструкции. Верни только Markdown-документ.'],
        ], [
            'temperature' => $temperature,
            'max_tokens' => $maxTokens,
        ]);

        $markdown = $this->cleanMarkdown((string)($response['content'] ?? ''));
        if ($markdown === '') {
            throw new \RuntimeException('Модель вернула пустую сводку. Попробуйте ещё раз или сократите материалы.');
        }
        if (!str_starts_with($markdown, '#')) {
            $markdown = '# Сводка по заказчику: ' . $customer . "\n\n" . $markdown;
        }

        $dir = $this->usersDir . '/' . $chatId . '/summaries';
        $base = Text::slug($customer, 'customer', 40) . '-summary-' . date('Ymd-His');
        $path = Filesystem::uniquePath($dir, $base, 'md');
        Filesystem::atomicWrite($path, $markdown . "\n", 0600);
        if ($useDraft) {
            $this->state->clearDraft($chatId);
        }
        $delivered = $this->deliverFile($chatId, $path, 'Сводка по заказчику: ' . $customer);
        return [
            'status' => 'ok',
            'message' => $delivered
                ? 'Сводка по заказчику «' . $customer . '» готова и отправлена файлом .md.'
                : 'Сводка по заказчику «' . $customer . '» сохранена на сервере, но отправить файл в Telegram сейчас не удалось.',
            'file' => 'summaries/' . basename($path),
            'delivered' => $delivered,
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function createCompanyReport(array $args, int $chatId, bool $useDraft): array
    {
        $data = $this->normalizeReport($args);
        if ($useDraft) {
            $data = $this->mergeDraft('report', $data, $chatId);
        }

        $company = trim((string)($data['company'] ?? ''));
        if ($company === '') {
            return $this->needsClarification(
                $chatId,
                'report',
                $data,
                'Уточните, пожалуйста, название компании, по которой подготовить аналитический отчёт по открытым источникам. Можно сразу указать ЛПР, наши услуги и сайт компании.'
            );
        }

        $decisionMaker = trim((string)($data['decision_maker'] ?? ''));
        $ourServices = trim((string)($data['our_services'] ?? ''));
        $details = trim((string)($data['details'] ?? ''));
        $website = trim((string)($data['website'] ?? ''));
        $promptFile = $this->promptsDir . '/company-report.md';
        $system = Prompt::render($promptFile, [
            'company' => $company,
            'decision_maker' => $decisionMaker !== '' ? $decisionMaker : 'не указан — определи по открытым данным, кто принимает решения по ИТ',
            'our_services' => $ourServices !== '' ? $ourServices : 'не указаны — считай нас системным интегратором полного цикла',
            'details' => $details !== '' ? $details : 'не указаны',
            'now' => date('d.m.Y'),
            'timezone' => $this->timezone->getName(),
        ]);

        $searchResults = max(3, min(15, (int)($this->reportConfig['search_results'] ?? 8)));
        $searchChars = max(1000, min(20000, (int)($this->reportConfig['search_chars'] ?? 5000)));
        $fetchPages = max(0, min(10, (int)($this->reportConfig['fetch_pages'] ?? 4)));
        $fetchTokens = max(1000, min(20000, (int)($this->reportConfig['fetch_tokens'] ?? 5000)));
        $maxTokens = max(2000, min(32000, (int)($this->reportConfig['max_tokens'] ?? 24000)));
        $temperature = (float)($this->reportConfig['temperature'] ?? 0.2);
        $timeout = max(30, min(360, (int)($this->reportConfig['timeout'] ?? 240)));
        $reasoningEffort = trim((string)($this->reportConfig['reasoning_effort'] ?? 'low'));

        $tools = [[
            'type' => 'routerai:web_search',
            'parameters' => [
                'engine' => 'exa',
                'max_results' => $searchResults,
                'max_characters' => $searchChars,
                'search_context_size' => 'medium',
            ],
        ]];
        $urls = $this->extractReportUrls($website, $details);
        if ($urls !== [] && $fetchPages > 0) {
            $tools[] = [
                'type' => 'routerai:web_fetch',
                'parameters' => [
                    'urls' => array_slice($urls, 0, $fetchPages),
                    'max_content_tokens' => $fetchTokens,
                ],
            ];
        }

        $query = 'Компания: ' . $company . '.';
        if ($decisionMaker !== '') {
            $query .= ' ЛПР: ' . $decisionMaker . '.';
        }
        if ($ourServices !== '') {
            $query .= ' Наши услуги: ' . $ourServices . '.';
        }
        if ($details !== '') {
            $query .= ' Дополнительные вводные: ' . $details . '.';
        }
        $query .= ' Найди в открытых источниках информацию о компании: профиль, финансы, ИТ-проекты и ИИ-инициативы, ЛПР, отрасль, тендеры и риски.';

        $messages = [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $query],
        ];
        $options = [
            'tools' => $tools,
            'temperature' => $temperature,
            'max_tokens' => $maxTokens,
            'timeout' => $timeout,
        ];
        if ($reasoningEffort !== '') {
            $options['reasoning_effort'] = $reasoningEffort;
        }
        $response = $this->llm->chat($messages, $options);
        $raw = trim((string)($response['content'] ?? ''));
        // Reasoning-модель может израсходовать лимит на рассуждения и вернуть пустой content.
        // Один раз повторяем с увеличенным лимитом, если он ещё не максимальный.
        if (($raw === '' || (($response['finish_reason'] ?? null) === 'length')) && $maxTokens < 32000) {
            $options['max_tokens'] = min(32000, $maxTokens + 8000);
            $this->logger->info('Повтор генерации отчёта с увеличенным лимитом токенов', [
                'chat_id' => $chatId,
                'max_tokens' => $options['max_tokens'],
                'finish_reason' => $response['finish_reason'] ?? null,
            ]);
            $response = $this->llm->chat($messages, $options);
            $raw = trim((string)($response['content'] ?? ''));
        }
        if (preg_match('/^CLARIFY:\s*(.+)$/su', $raw, $m)) {
            return $this->needsClarification($chatId, 'report', $data, trim($m[1]));
        }
        if (preg_match('/^NO_SEARCH:\s*(.*)$/su', $raw, $m)) {
            $reason = trim($m[1]);
            return [
                'status' => 'error',
                'message' => 'Не удалось выполнить обязательный веб-поиск' . ($reason !== '' ? ': ' . Text::truncate($reason, 200) : '') . '. Отчёт не составлен.',
            ];
        }

        $markdown = $this->cleanMarkdown($raw);
        if ($markdown === '') {
            throw new \RuntimeException('Модель вернула пустой отчёт. Попробуйте ещё раз.');
        }
        if (!str_starts_with($markdown, '#')) {
            $markdown = '# Аналитический отчёт о потенциальном клиенте: ' . $company . "\n\n" . $markdown;
        }

        $sources = $this->extractAnnotationSources(is_array($response['annotations'] ?? null) ? $response['annotations'] : []);
        if ($sources !== []) {
            $markdown .= "\n\n## Приложение. Ссылки из веб-поиска\n";
            foreach ($sources as $url => $title) {
                $markdown .= "\n- [" . $title . '](' . $url . ')';
            }
        }

        $docx = Docx::fromMarkdown($markdown, 'Аналитический отчёт: ' . $company);
        $dir = $this->usersDir . '/' . $chatId . '/reports';
        $base = Text::slug($company, 'company', 40) . '-report-' . date('Ymd-His');
        $path = Filesystem::uniquePath($dir, $base, 'docx');
        Filesystem::atomicWrite($path, $docx, 0600);
        if ($useDraft) {
            $this->state->clearDraft($chatId);
        }
        $delivered = $this->deliverFile($chatId, $path, 'Аналитический отчёт о компании: ' . $company);
        return [
            'status' => 'ok',
            'message' => $delivered
                ? 'Аналитический отчёт о компании «' . $company . '» готов и отправлен файлом .docx.'
                : 'Аналитический отчёт о компании «' . $company . '» сохранён на сервере, но отправить файл в Telegram сейчас не удалось.',
            'file' => 'reports/' . basename($path),
            'delivered' => $delivered,
            'sources_count' => count($sources),
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function askUser(array $args, int $chatId): array
    {
        $question = trim((string)($args['question'] ?? ''));
        if ($question === '') {
            $question = 'Уточните, пожалуйста, детали.';
        }
        $kind = (string)($args['draft_kind'] ?? '');
        $draft = isset($args['draft']) && is_array($args['draft']) ? $args['draft'] : [];

        if ($kind === 'none') {
            $this->state->clearDraft($chatId);
        } elseif (in_array($kind, ['contact', 'event', 'note', 'document', 'summary', 'report'], true)) {
            $normalized = match ($kind) {
                'contact' => $this->normalizeContact($draft),
                'event' => $this->normalizeEvent($draft),
                'document' => $this->normalizeDocument($draft),
                'summary' => $this->normalizeSummary($draft),
                'report' => $this->normalizeReport($draft),
                default => $this->normalizeNote($draft),
            };
            $merged = $this->mergeDraft($kind, $normalized, $chatId);
            $this->state->saveDraft($chatId, $kind, $merged);
        }
        // Если kind пустой — существующий черновик не трогаем.

        return [
            'status' => 'needs_clarification',
            'question' => $question,
            '_forced_reply' => $question,
        ];
    }

    /** @return array<string, mixed> */
    private function cancelDraft(int $chatId): array
    {
        $this->state->clearDraft($chatId);
        return ['status' => 'ok', 'message' => 'Черновик отменён.'];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function needsClarification(int $chatId, string $kind, array $data, string $question): array
    {
        $this->state->saveDraft($chatId, $kind, $data);
        return [
            'status' => 'needs_clarification',
            'question' => $question,
            'missing' => true,
            '_forced_reply' => $question,
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function mergeDraft(string $kind, array $data, int $chatId): array
    {
        $draft = $this->state->getDraft($chatId);
        if ($draft === null || $draft['kind'] !== $kind) {
            return $data;
        }
        $merged = $draft['data'];
        foreach ($data as $key => $value) {
            if ($value === null || $value === '' || $value === []) {
                continue;
            }
            $merged[$key] = $value;
        }
        return $merged;
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function normalizeContact(array $args): array
    {
        $phones = $this->listArg($args, 'phones', ['phone'], false);
        $emails = $this->listArg($args, 'emails', ['email'], true);
        return [
            'first_name' => Text::truncate($this->strArg($args, 'first_name'), 120),
            'last_name' => Text::truncate($this->strArg($args, 'last_name'), 120),
            'org' => Text::truncate($this->strArg($args, 'org'), 200),
            'title' => Text::truncate($this->strArg($args, 'title'), 200),
            'phones' => array_slice($phones, 0, 10),
            'emails' => array_slice($emails, 0, 10),
            'website' => Text::truncate($this->strArg($args, 'website'), 300),
            'address' => Text::truncate($this->strArg($args, 'address'), 300),
            'telegram' => Text::truncate($this->strArg($args, 'telegram'), 200),
            'note' => Text::truncate($this->strArg($args, 'note'), 1500),
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function normalizeEvent(array $args): array
    {
        $data = [
            'title' => Text::truncate($this->strArg($args, 'title'), 200),
            'start' => Text::truncate($this->strArg($args, 'start'), 60),
            'end' => Text::truncate($this->strArg($args, 'end'), 60),
            'location' => Text::truncate($this->strArg($args, 'location'), 300),
            'description' => Text::truncate($this->strArg($args, 'description'), 2000),
        ];
        if (array_key_exists('all_day', $args) && $args['all_day'] !== null && $args['all_day'] !== '') {
            $data['all_day'] = $this->boolArg($args['all_day']);
        }
        if (array_key_exists('reminder_minutes', $args) && $args['reminder_minutes'] !== '' && $args['reminder_minutes'] !== null) {
            $data['reminder_minutes'] = max(0, min(10080, (int)$args['reminder_minutes']));
        }
        return $data;
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function normalizeDocument(array $args): array
    {
        $format = strtolower(ltrim(trim($this->strArg($args, 'format')), '.'));
        $format = match ($format) {
            'word', 'doc', 'docx', 'ворд', 'докс' => 'docx',
            'excel', 'xls', 'xlsx', 'эксель', 'иксэль', 'таблица' => 'xlsx',
            default => $format,
        };
        return [
            'format' => $format,
            'title' => Text::truncate($this->strArg($args, 'title'), 200),
            'content' => Text::truncate($this->strArg($args, 'content'), 60000),
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function normalizeNote(array $args): array
    {
        return [
            'title' => Text::truncate($this->strArg($args, 'title'), 150),
            'content' => Text::truncate($this->strArg($args, 'content'), 12000),
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function normalizeSummary(array $args): array
    {
        $maxMaterials = max(1000, min(60000, (int)($this->summaryConfig['max_materials_chars'] ?? 16000)));
        return [
            'customer' => Text::truncate($this->strArg($args, 'customer'), 200),
            'materials' => Text::truncate($this->strArg($args, 'materials'), $maxMaterials),
            'purpose' => Text::truncate($this->strArg($args, 'purpose'), 300),
            'our_offer' => Text::truncate($this->strArg($args, 'our_offer'), 600),
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function normalizeReport(array $args): array
    {
        return [
            'company' => Text::truncate($this->strArg($args, 'company'), 250),
            'decision_maker' => Text::truncate($this->strArg($args, 'decision_maker'), 300),
            'our_services' => Text::truncate($this->strArg($args, 'our_services'), 600),
            'details' => Text::truncate($this->strArg($args, 'details'), 1500),
            'website' => Text::truncate($this->strArg($args, 'website'), 500),
        ];
    }

    /**
     * Достать публичные http(s)-ссылки из website/details для чтения страниц.
     *
     * @return list<string>
     */
    private function extractReportUrls(string $website, string $details): array
    {
        $candidates = Text::extractUrls($website . ' ' . $details);
        $website = trim($website);
        if ($website !== '' && !preg_match('#^https?://#i', $website)) {
            $maybe = preg_replace('#^www\.#i', '', $website) ?? $website;
            if (preg_match('/^[a-z0-9][a-z0-9.-]*\.[a-z]{2,}(?::\d+)?(?:\/[^\s]*)?$/iu', $maybe)) {
                $candidates[] = 'https://' . $maybe;
            }
        }
        if (preg_match_all('/(?:сайт|сайта|site|url)\s*[:\-—]?\s*((?:https?:\/\/)?[a-z0-9][a-z0-9.-]*\.[a-z]{2,}(?:\/[^\s,;)]*)?)/iu', $details, $m)) {
            foreach ($m[1] as $raw) {
                $raw = trim($raw);
                $candidates[] = preg_match('#^https?://#i', $raw) ? $raw : 'https://' . $raw;
            }
        }
        $out = [];
        foreach ($candidates as $url) {
            $url = trim($url);
            if (!filter_var($url, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $url)) {
                continue;
            }
            $out[$url] = true;
        }
        return array_keys($out);
    }

    /**
     * @param array<mixed> $annotations
     * @return array<string, string> url => title
     */
    private function extractAnnotationSources(array $annotations): array
    {
        $sources = [];
        foreach ($annotations as $annotation) {
            if (!is_array($annotation)) {
                continue;
            }
            $citation = is_array($annotation['url_citation'] ?? null) ? $annotation['url_citation'] : $annotation;
            $url = trim((string)($citation['url'] ?? ''));
            if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $url)) {
                continue;
            }
            $title = trim((string)($citation['title'] ?? ''));
            if ($title === '') {
                $host = (string)(parse_url($url, PHP_URL_HOST) ?: $url);
                $title = $host;
            }
            $title = Text::truncate(Text::normalizeSpace($title), 160);
            if (!isset($sources[$url])) {
                $sources[$url] = $title;
            }
        }
        return $sources;
    }

    /** Убрать обёртку ```markdown ... ``` и лишние пустые строки по краям. */
    private function cleanMarkdown(string $markdown): string
    {
        $markdown = trim($markdown);
        if (preg_match('/^```(?:markdown|md)?\s*\n(.*)\n```$/isu', $markdown, $m)) {
            $markdown = trim((string)$m[1]);
        }
        return $markdown;
    }

    /** @param array<string, mixed> $args */
    private function strArg(array $args, string $key): string
    {
        $value = $args[$key] ?? '';
        if (is_array($value)) {
            $value = implode(', ', array_map(static fn($v) => is_scalar($v) ? (string)$v : '', $value));
        }
        if (!is_scalar($value)) {
            return '';
        }
        return trim((string)$value);
    }

    /**
     * @param array<string, mixed> $args
     * @param list<string> $aliases
     * @return list<string>
     */
    private function listArg(array $args, string $key, array $aliases, bool $splitComma): array
    {
        $values = [];
        foreach (array_merge([$key], $aliases) as $name) {
            if (!array_key_exists($name, $args)) {
                continue;
            }
            $raw = $args[$name];
            if (is_array($raw)) {
                foreach ($raw as $item) {
                    if (is_scalar($item) && trim((string)$item) !== '') {
                        $values[] = trim((string)$item);
                    }
                }
            } elseif (is_scalar($raw)) {
                $pattern = $splitComma ? '/[\r\n,;]+/' : '/[\r\n;]+/';
                foreach (preg_split($pattern, (string)$raw) ?: [] as $item) {
                    $item = trim($item);
                    if ($item !== '') {
                        $values[] = $item;
                    }
                }
            }
        }
        return array_values(array_unique($values));
    }

    private function boolArg(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return $value != 0;
        }
        return in_array(strtolower(trim((string)$value)), ['1', 'true', 'yes', 'on', 'да'], true);
    }

    private function deliverFile(int $chatId, string $path, string $caption): bool
    {
        try {
            $this->telegram->sendDocument($chatId, $path, $caption);
            return true;
        } catch (\Throwable $e) {
            $this->logger->error('Не удалось отправить документ в Telegram', [
                'chat_id' => $chatId,
                'file' => basename($path),
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }
}
