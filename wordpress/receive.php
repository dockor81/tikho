<?php
/**
 * Быстрый приём отправок со страниц сайта.
 *
 * WordPress загружается в облегчённом режиме (SHORTINIT): только база и настройки, без тем и плагинов,
 * поэтому приём быстрый даже на медленном хостинге. Если хостинг или защита сайта запрещает
 * прямое обращение к файлам плагина, переключите в настройках tikho приём на REST API WordPress.
 */

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}

define('SHORTINIT', true);

// wp-load.php — в корне WordPress, выше папки плагинов.
$tikhoLoad = '';
for ($tikhoDir = dirname(__DIR__), $tikhoStep = 0; $tikhoStep < 8; $tikhoDir = dirname($tikhoDir), $tikhoStep++) {
    if (is_file($tikhoDir . '/wp-load.php')) {
        $tikhoLoad = $tikhoDir . '/wp-load.php';
        break;
    }
}
if ($tikhoLoad === '') {
    http_response_code(500);
    exit;
}
require $tikhoLoad;

require_once __DIR__ . '/core/autoload.php';
require_once __DIR__ . '/includes/Settings.php';
require_once __DIR__ . '/includes/WpdbStore.php';

$tikhoStatus = (new Tikho\Receiver(
    Tikho\WordPress\Settings::config(),
    new Tikho\WordPress\WpdbStore($GLOBALS['wpdb'])
))->handle(
    (string) file_get_contents('php://input'),
    isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : '',
    isset($_SERVER['HTTP_ORIGIN']) ? (string) $_SERVER['HTTP_ORIGIN'] : '',
    time()
);

http_response_code($tikhoStatus);
header('Cache-Control: no-store');
exit;
