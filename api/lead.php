<?php
declare(strict_types=1);

// Обработчик заявок с сайта: проверяет заявку и пересылает её в группу «Заявки» в Telegram.
// Браузер (js/forms.js) шлёт POST с JSON: {"form", "page", "name", "phone", "website"}.
// Ответ — JSON {"ok":true} или {"ok":false}, без подробностей, что именно не так (правило CLAUDE.md).
// Три проверки по порядку: формат, ловушка для ботов, частота.

require __DIR__ . '/../server/telegram.php';

// Ошибки PHP — только в журнал сервера, в ответ посетителю они не попадают
ini_set('display_errors', '0');

const MAX_BODY = 2048;     // байт; обычная заявка — около 150
const NAME_MAX = 50;       // символов, как maxlength у поля имени
const RATE_LIMIT = 3;      // заявок с одного IP...
const RATE_WINDOW = 600;   // ...за 10 минут

// Метки форм (скрытое поле form) → как форма называется в сообщении для менеджеров
const FORMS = [
    'callback' => 'Вікно «Зворотній дзвінок»',
    'consultation' => 'Вікно «Консультація»',
    'consultation-block' => 'Блок «Безкоштовна консультація»',
    'consultation-kod95' => 'Блок «Отримати КОД 95»',
    'consultation-chipcard' => 'Блок «Отримати ЧІП-КАРТУ»',
    'contacts' => 'Форма «Передзвонити вам?»',
];

// Адреса страниц (поле page) → название в сообщении; чистые адреса появятся на хостинге (шаг 29)
const PAGES = [
    '/' => 'Головна',
    '/index.html' => 'Головна',
    '/kod95ukr' => 'Код 95',
    '/kod95ukr.html' => 'Код 95',
    '/chipcard' => 'Чіп-карта',
    '/chipcard.html' => 'Чіп-карта',
    '/contacts' => 'Контакти',
    '/contacts.html' => 'Контакти',
    '/faq' => 'Часті запитання',
    '/faq.html' => 'Часті запитання',
];

function respond(int $status, bool $ok): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo $ok ? '{"ok":true}' : '{"ok":false}';
    exit;
}

// Папка private/: на хостинге — рядом с папкой сайта, вне публичной части.
// В проекте (private/ в .gitignore) её ищем только на компьютере, под встроенным сервером PHP:
// на хостинге настройки внутри папки сайта не принимаются.
function private_dir(): ?string
{
    $outside = dirname(__DIR__, 2) . '/private';
    if (is_dir($outside)) {
        return $outside;
    }
    $inside = dirname(__DIR__) . '/private';
    if (PHP_SAPI === 'cli-server' && is_dir($inside)) {
        return $inside;
    }
    return null;
}

// Настройки из private/config.php; null, если файла нет или значения пустые
function load_config(string $dir): ?array
{
    $file = $dir . '/config.php';
    if (!is_file($file)) {
        return null;
    }
    $config = require $file;
    if (!is_array($config)) {
        return null;
    }
    foreach (['telegram_token', 'telegram_chat_id'] as $key) {
        if (!is_string($config[$key] ?? null) || $config[$key] === '') {
            return null;
        }
    }
    return $config;
}

// Частота: в private/ratelimit/ по файлу на IP со временем его последних принятых заявок.
// Имя файла — хеш IP: сам адрес не хранится, а двоеточия IPv6 нельзя использовать в именах файлов Windows.
// Если папку или файл создать не удалось, заявку пропускаем и пишем в журнал: потерять клиента хуже, чем пропустить спам.
function rate_allow(string $dir, string $ip): bool
{
    $folder = $dir . '/ratelimit';
    if (!is_dir($folder) && !@mkdir($folder, 0700, true) && !is_dir($folder)) {
        error_log('lead: не удалось создать папку ratelimit');
        return true;
    }

    $handle = @fopen($folder . '/' . hash('sha256', $ip) . '.json', 'c+');
    if ($handle === false) {
        error_log('lead: не удалось открыть файл частоты');
        return true;
    }

    // Блокировка: две одновременные заявки с одного IP не прочитают старый список вдвоём
    flock($handle, LOCK_EX);
    $now = time();
    $saved = json_decode(stream_get_contents($handle) ?: '[]', true);
    $recent = array_values(array_filter(
        is_array($saved) ? $saved : [],
        fn ($time) => is_int($time) && $time > $now - RATE_WINDOW
    ));

    $allowed = count($recent) < RATE_LIMIT;
    if ($allowed) {
        $recent[] = $now;
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, json_encode($recent));
    }
    flock($handle, LOCK_UN);
    fclose($handle);

    // Изредка удаляем файлы IP, которые давно не присылали заявок, чтобы папка не росла
    if (random_int(1, 50) === 1) {
        foreach (glob($folder . '/*.json') ?: [] as $file) {
            if (filemtime($file) < $now - RATE_WINDOW) {
                @unlink($file);
            }
        }
    }

    return $allowed;
}

// --- Запрос ---

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    respond(405, false);
}

// Только JSON: такой запрос с чужого сайта браузер без нашего разрешения (CORS) не отправит
if (!str_starts_with(strtolower($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
    respond(400, false);
}

$raw = file_get_contents('php://input', false, null, 0, MAX_BODY + 1);
if ($raw === false || strlen($raw) > MAX_BODY) {
    respond(400, false);
}

try {
    $data = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
} catch (JsonException) {
    respond(400, false);
}
if (!is_array($data) || array_is_list($data)) {
    respond(400, false);
}

// 1. Формат. Берём только известные поля (остальные отбрасываем), каждое должно быть строкой
$fields = [];
foreach (['form', 'page', 'name', 'phone', 'website'] as $key) {
    $value = $data[$key] ?? '';
    if (!is_string($value)) {
        respond(400, false);
    }
    $fields[$key] = $value;
}

$name = trim($fields['name']);
if (
    !array_key_exists($fields['form'], FORMS)
    || !array_key_exists($fields['page'], PAGES)
    || preg_match('/^\+380\d{9}$/', $fields['phone']) !== 1
    || mb_strlen($name) > NAME_MAX
    // Управляющие и невидимые символы (перевод строки, смена направления текста и т. п.)
    || preg_match('/\p{C}/u', $name) !== 0
) {
    respond(400, false);
}

// 2. Ловушка: человек скрытое поле не видит и не заполняет. Боту отвечаем «ок», чтобы он не понял, что пойман
if ($fields['website'] !== '') {
    respond(200, true);
}

$dir = private_dir();
$config = $dir === null ? null : load_config($dir);
if ($config === null) {
    error_log('lead: нет папки private/ или настроек в private/config.php');
    respond(500, false);
}

// 3. Частота
$ip = filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: 'unknown';
if (!rate_allow($dir, $ip)) {
    respond(429, false);
}

// Сообщение в группу: всё, что пришло из формы, экранируется
$time = (new DateTimeImmutable('now', new DateTimeZone('Europe/Kyiv')))->format('d.m.Y H:i');
$lines = [
    '📩 <b>Нова заявка з сайту</b>',
    '<b>Форма:</b> ' . telegram_escape(FORMS[$fields['form']]),
    '<b>Сторінка:</b> ' . telegram_escape(PAGES[$fields['page']]),
];
if ($name !== '') {
    $lines[] = "<b>Ім'я:</b> " . telegram_escape($name);
}
$lines[] = '<b>Телефон:</b> ' . telegram_escape($fields['phone']);
$lines[] = '<b>Час:</b> ' . $time;

if (!telegram_send($config['telegram_token'], $config['telegram_chat_id'], implode("\n", $lines))) {
    respond(502, false);
}

respond(200, true);
