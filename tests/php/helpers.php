<?php
declare(strict_types=1);

namespace Tikho\Tests;

use Tikho\Config;
use Tikho\PdoStore;

final class Failure extends \Exception
{
}

final class Skip extends \Exception
{
}

/** @param mixed $expected @param mixed $actual */
function same($expected, $actual, string $message = ''): void
{
    if ($expected !== $actual) {
        throw new Failure(($message !== '' ? $message . ': ' : '') . 'ожидалось ' . var_export($expected, true) . ', получено ' . var_export($actual, true));
    }
}

function ok(bool $condition, string $message): void
{
    if (!$condition) {
        throw new Failure($message);
    }
}

/** Типичные строки браузеров для тестов. */
const CHROME_WINDOWS = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
const SAFARI_IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1';
const YANDEX_ANDROID = 'Mozilla/5.0 (Linux; Android 14; SM-A546B) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 YaBrowser/24.12.1.100.00 SA/3 Mobile Safari/537.36';

/** Время для тестов: 25.11.2026 12:34:56 UTC. */
function moment(int $hour = 12, int $minute = 34, int $day = 25): int
{
    return gmmktime($hour, $minute, 56, 11, $day, 2026);
}

/**
 * Хранилища для тестов: SQLite в памяти всегда, MySQL — если задан TIKHO_MYSQL_DSN.
 * «sqlite-old» — та же SQLite, но запись идёт так, как на SQLite старше 3.24.
 *
 * @return array<string, PdoStore>
 */
function stores(): array
{
    $old = new PdoStore(new \PDO('sqlite::memory:'));
    $flag = new \ReflectionProperty(PdoStore::class, 'oldSqlite');
    if (PHP_VERSION_ID < 80100) {
        $flag->setAccessible(true); // до PHP 8.1 без этого закрытое свойство не изменить
    }
    $flag->setValue($old, true);
    $stores = ['sqlite' => new PdoStore(new \PDO('sqlite::memory:')), 'sqlite-old' => $old];
    $dsn = getenv('TIKHO_MYSQL_DSN');
    if (is_string($dsn) && $dsn !== '') {
        $pdo = new \PDO($dsn, (string) getenv('TIKHO_MYSQL_USER'), (string) getenv('TIKHO_MYSQL_PASSWORD'));
        $prefix = 'tikho_t' . bin2hex(random_bytes(3)) . '_';
        $stores['mysql'] = new PdoStore($pdo, $prefix);
    }
    foreach ($stores as $store) {
        $store->install();
    }
    return $stores;
}

/** @param array<string, mixed> $values */
function config(array $values = []): Config
{
    return new Config($values + ['mode' => 'on', 'test_key' => 'proverka', 'export_key' => 'vygruzka']);
}

/** @param array<string, mixed> $data */
function body(array $data): string
{
    return json_encode($data + ['v' => 1, 'p' => '/', 'm' => 'b'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}
