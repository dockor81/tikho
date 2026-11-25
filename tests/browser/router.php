<?php
/**
 * Учебный сервер для проверки скрипта в браузере:
 *   TIKHO_DB=файл.sqlite TIKHO_CONFIG=настройки.json php -S 127.0.0.1:8090 tests/browser/router.php
 * Не для работы на сайте: в настоящем приёмнике свои проверки и настройки.
 */
declare(strict_types=1);

require __DIR__ . '/../../src/php/autoload.php';

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

if ($path === '/tikho.js') {
    header('Content-Type: text/javascript; charset=utf-8');
    header('Cache-Control: no-store');
    readfile(__DIR__ . '/../../src/tikho.js');
    return true;
}

if ($path === '/in') {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        return true;
    }
    $settings = json_decode((string) @file_get_contents((string) getenv('TIKHO_CONFIG')), true);
    $config = new Tikho\Config(is_array($settings) ? $settings : []);
    $store = Tikho\PdoStore::sqlite((string) getenv('TIKHO_DB'));
    $store->install();
    $status = (new Tikho\Receiver($config, $store))->handle(
        (string) file_get_contents('php://input'),
        (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''),
        (string) ($_SERVER['HTTP_ORIGIN'] ?? ''),
        time()
    );
    http_response_code($status);
    header('Cache-Control: no-store');
    return true;
}

// Любой другой адрес — тестовая страница. Страницы «Спасибо» и разделы приложения — та же страница.
$page = strpos($path, '/app') === 0 ? 'app.html' : 'site.html';
header('Content-Type: text/html; charset=utf-8');
readfile(__DIR__ . '/pages/' . $page);
return true;
