<?php
/**
 * Автозагрузка классов tikho без Composer: подключите этот файл, и классы Tikho\… найдутся сами.
 */
declare(strict_types=1);

// Метка «основа подключена правильно»: файлы классов без неё ничего не делают (защита от прямого вызова).
defined('TIKHO_CORE') || define('TIKHO_CORE', true);

spl_autoload_register(static function (string $class): void {
    if (strpos($class, 'Tikho\\') !== 0) {
        return;
    }
    $file = __DIR__ . '/' . substr($class, 6) . '.php';
    if (is_file($file)) {
        require $file;
    }
});
