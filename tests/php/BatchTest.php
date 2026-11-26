<?php
declare(strict_types=1);

use Tikho\Batch;
use Tikho\Text;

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
            ['form', str_repeat('ж', 80)], ['callback', 'вверху'], ['Bad-Name'], ['x'], [5], 'строка', [],
        ]], 50, true);
        same([
            ['view', ''], ['view', 'entry'], ['s25', ''], ['s100', ''], ['time', '60'],
            ['phone', '1234'], ['phone', ''], ['email', ''],
            ['messenger', 'telegram'], ['messenger', 'other'], ['download', 'price.pdf'],
            ['form', str_repeat('ж', 50)], ['callback', 'вверху'], ['x', ''],
        ], $b->events);
    },

    'похожее на личные данные скрывается' => function (): void {
        $mask = static function (string $v): string {
            return Text::mask($v);
        };
        same('(скрыто)', $mask('ivan.petrov@mail.ru'));
        same('(скрыто)', $mask('ivan%40mail.ru'), 'закодированный e-mail');
        same('(скрыто)', $mask('+7 (900) 000-12-34'), 'телефон с разделителями');
        same('/catalog/(скрыто)', $mask('/catalog/1234567'), '7 цифр подряд');
        same('/catalog/123456', $mask('/catalog/123456'), '6 цифр — номер товара остаётся');
        same('/blog/2026-11-25-novost', $mask('/blog/2026-11-25-novost'), 'дата остаётся');
        same('/order/(скрыто)', $mask('/order/550e8400-e29b-41d4-a716-446655440000'), 'UUID');
        same('client_48213', $mask('client_48213'), 'короткий номер остаётся');
        // Метки рекламы: номера кампаний и объявлений остаются, телефоны — нет.
        same('1234567', Text::mask('1234567', true), 'номер кампании');
        same('16123456789', Text::mask('16123456789', true), 'номер объявления, 11 цифр');
        same('(скрыто)', Text::mask('89001234567', true), 'телефон 11 цифр с 8');
        same('(скрыто)', Text::mask('7 (900) 000-12-34', true), 'телефон с 7 и разделителями');
        same('(скрыто)', Text::mask('+7 900 000 12 34', true), 'телефон с плюсом');
        same('(скрыто)', Text::mask('ivan@mail.ru', true), 'e-mail скрывается всегда');

        $b = Batch::fromArray([
            'p' => '/lk/ivan@mail.ru/zakaz',
            'u' => ['rassylka', 'email', 'noyabr', 'ivan.petrov@mail.ru', 'id1234567'],
            'e' => [['view'], ['download', 'schet-1234567.pdf'], ['callback', 'tel 70000000000'], ['phone', '4567']],
        ], 50, true);
        same('/lk/(скрыто)/zakaz', $b->page, 'адрес страницы');
        same(['rassylka', 'email', 'noyabr', '(скрыто)', 'id1234567'], $b->utm, 'e-mail скрыт; номера в метках скрывает приём только для рассылок');
        same([['view', ''], ['download', 'schet-(скрыто).pdf'], ['callback', 'tel (скрыто)'], ['phone', '4567']], $b->events);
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
