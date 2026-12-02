<?php
/**
 * Автотесты PHP без зависимостей: php tests/run.php
 *
 * Каждый файл tests/php/*Test.php возвращает массив «название → функция».
 * Для MySQL задайте переменные TIKHO_MYSQL_DSN, TIKHO_MYSQL_USER, TIKHO_MYSQL_PASSWORD.
 */
declare(strict_types=1);

require __DIR__ . '/../src/php/autoload.php';
require __DIR__ . '/php/helpers.php';

error_reporting(E_ALL);
set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
    throw new ErrorException($message, 0, $level, $file, $line);
});

$filter = $argv[1] ?? '';
$passed = 0;
$failed = [];

foreach (glob(__DIR__ . '/php/*Test.php') ?: [] as $file) {
    $suite = basename($file, '.php');
    $tests = require $file;
    foreach ($tests as $name => $test) {
        $title = "$suite: $name";
        if ($filter !== '' && stripos($title, $filter) === false) {
            continue;
        }
        try {
            $test();
            $passed++;
            echo '.';
        } catch (Tikho\Tests\Skip $e) {
            echo 's';
        } catch (Throwable $e) {
            $failed[] = "$title\n    " . get_class($e) . ': ' . $e->getMessage() . "\n    " . $e->getFile() . ':' . $e->getLine();
            echo 'F';
        }
    }
}

echo "\n\n";
foreach ($failed as $failure) {
    echo "ОШИБКА  $failure\n\n";
}
echo 'Пройдено: ' . $passed . ', ошибок: ' . count($failed) . ', PHP ' . PHP_VERSION
    . ', SQLite ' . (new PDO('sqlite::memory:'))->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n";
exit($failed === [] ? 0 : 1);
