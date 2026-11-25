<?php
declare(strict_types=1);

use Tikho\Batch;

use function Tikho\Tests\ok;
use function Tikho\Tests\same;

return [
    'поля отправки проверяются и чистятся' => function (): void {
        $b = Batch::fromArray([
            'p' => "/каталог/\x01товар",
            'r' => 'WWW.Example.ORG',
            'i' => 0,
            'u' => ['yandex', 'cpc', 'zima', 'banner_1', str_repeat('я', 150)],
            'a' => 1,
            'k' => 'ключ',
            'm' => 'f',
            'e' => [['view']],
        ], 50, true);
        same('/каталог/товар', $b->page);
        same('example.org', $b->referrer);
        same(false, $b->inner);
        same(true, $b->adClick);
        same('f', $b->method);
        same('ключ', $b->key);
        same(['yandex', 'cpc', 'zima', 'banner_1', str_repeat('я', 100)], $b->utm, 'метка обрезается до 100 символов');
    },

    'мусор вместо полей не ломает разбор' => function (): void {
        $b = Batch::fromArray(['p' => ['x'], 'r' => 'not a host!', 'u' => 'строка', 'k' => 5, 'm' => 'x', 'e' => 'нет'], 50, true);
        same('/', $b->page);
        same('', $b->referrer);
        same(['', '', '', '', ''], $b->utm);
        same('', $b->key);
        same('b', $b->method);
        same([], $b->events);
        same('/', Batch::fromArray(['p' => 'http://evil.example/'], 50, true)->page, 'путь только от корня');
    },

    'события: значения проверяются' => function (): void {
        $b = Batch::fromArray(['e' => [
            ['view', 'лишнее'], ['view', 'entry'], ['s25'], ['s100'], ['time', '60'], ['time', '61'],
            ['phone', '1234'], ['phone', '+7 999 000-11-22'], ['email', 'ivan@example.org'],
            ['messenger', 'telegram'], ['messenger', 'icq'], ['download', 'price.pdf'],
            ['form', str_repeat('f', 80)], ['callback', 'вверху'], ['Bad-Name'], ['x'], [5], 'строка', [],
        ]], 50, true);
        same([
            ['view', ''], ['view', 'entry'], ['s25', ''], ['s100', ''], ['time', '60'],
            ['phone', '1234'], ['phone', ''], ['email', ''],
            ['messenger', 'telegram'], ['messenger', 'other'], ['download', 'price.pdf'],
            ['form', str_repeat('f', 50)], ['callback', 'вверху'], ['x', ''],
        ], $b->events);
    },

    'свои события можно отключить' => function (): void {
        $b = Batch::fromArray(['e' => [['view'], ['callback']]], 50, false);
        same([['view', '']], $b->events);
    },

    'лимит событий в отправке' => function (): void {
        $b = Batch::fromArray(['e' => array_fill(0, 60, ['s25'])], 50, true);
        ok($b->capped, 'лимит превышен');
        same(50, count($b->events));
    },

    'сигнал автоматического браузера' => function (): void {
        $b = Batch::fromArray(['wd' => 1, 'p' => '/proverka'], 50, true);
        ok($b->webdriver, 'признак webdriver');
        same('/proverka', $b->page);
    },
];
