<?php
// Роутер только для превью на компьютере: php -S 127.0.0.1:8000 scripts/dev-router.php (см. .claude/launch.json).
// Без него встроенный сервер PHP вместо несуществующего файла в корне сайта отдаёт главную с кодом 200,
// и ссылка с опечаткой в превью незаметна. На хостинге не используется: там то же делает .htaccess.

$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '/');
$target = $_SERVER['DOCUMENT_ROOT'] . $path;

// Файл или папка есть — отдаёт сам сервер (для папки — её index.html, .php — выполняет)
if (is_file($target) || is_dir($target)) {
    return false;
}

// Чистые адреса, как правило 4 в .htaccess: /kod95ukr отдаёт kod95ukr.html, адрес в браузере не меняется
if (preg_match('#^/[a-z0-9-]+$#', $path) === 1 && is_file($target . '.html')) {
    header('Content-Type: text/html; charset=UTF-8');
    readfile($target . '.html');
    return true;
}

http_response_code(404);
header('Content-Type: text/plain; charset=UTF-8');
echo "404 Not Found\n";
