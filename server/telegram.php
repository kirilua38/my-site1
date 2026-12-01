<?php
declare(strict_types=1);

// Отправка сообщения в Telegram через Bot API (метод sendMessage).
// Общая часть: её подключает обработчик заявок api/lead.php, потом возьмёт и бот-диалог.
// Только функция, ничего не выводит: открытый из браузера файл даёт пустую страницу.

/**
 * Отправляет текст с HTML-разметкой Telegram в чат. Возвращает true, если Telegram принял сообщение.
 * Текст из формы перед вызовом должен быть экранирован (см. telegram_escape).
 */
function telegram_send(string $token, string $chatId, string $html): bool
{
    $body = json_encode([
        'chat_id' => $chatId,
        'text' => $html,
        'parse_mode' => 'HTML',
        'link_preview_options' => ['is_disabled' => true],
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\n",
            'content' => $body,
            'timeout' => 10,
            // Читать ответ и при ошибке 4xx/5xx — в нём Telegram пишет причину
            'ignore_errors' => true,
        ],
    ]);

    // @ — чтобы предупреждение PHP не попало в журнал: в нём адрес запроса, а в адресе — токен
    $response = @file_get_contents("https://api.telegram.org/bot{$token}/sendMessage", false, $context);
    if ($response === false) {
        $error = error_get_last()['message'] ?? 'неизвестная ошибка';
        error_log('telegram_send: Telegram не ответил: ' . str_replace($token, '***', $error));
        return false;
    }

    $data = json_decode($response, true);
    if (!is_array($data) || ($data['ok'] ?? false) !== true) {
        $reason = is_array($data) ? (string) ($data['description'] ?? 'без описания') : 'ответ не JSON';
        error_log('telegram_send: Telegram отказал: ' . $reason);
        return false;
    }

    return true;
}

/**
 * Экранирует текст для HTML-разметки Telegram: < > & " ' становятся сущностями,
 * поэтому имя вида «<b>…» покажется как есть, а не сломает или подменит разметку сообщения.
 */
function telegram_escape(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401, 'UTF-8');
}
