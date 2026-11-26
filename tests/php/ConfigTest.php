<?php
declare(strict_types=1);

use Tikho\Config;

use function Tikho\Tests\ok;
use function Tikho\Tests\same;

return [
    'значения по умолчанию' => function (): void {
        $c = new Config();
        same('test', $c->mode(), 'после установки — режим проверки');
        same('Europe/Moscow', $c->timezone());
        same(400, $c->retentionDays());
        same(10000, $c->maxNewRows(), 'защита от накрутки: 10 000 новых строк в час');
        same(Config::DEFAULT_BOTS, $c->bots());
        same([], $c->allowedHosts());
        ok($c->customEvents(), 'свои события включены');
        ok(!$c->isTestKey(''), 'пустой ключ не подходит');
        ok(!$c->isExportKey('что-угодно'), 'без ключа выгрузки выгрузка закрыта');
    },

    'неверные значения заменяются значениями по умолчанию' => function (): void {
        $c = new Config([
            'mode' => 'maybe', 'timezone' => 'Mars/Olympus', 'retention_days' => 0,
            'max_events' => 'много', 'max_body' => 10, 'max_new_rows' => -5,
        ]);
        same(10000, $c->maxNewRows());
        same('test', $c->mode());
        same('Europe/Moscow', $c->timezone());
        same(400, $c->retentionDays());
        same(50, $c->maxEvents());
        same(16384, $c->maxBody());
    },

    'настройки из админки: числа строкой, списки текстом' => function (): void {
        $c = new Config([
            'mode' => 'on', 'timezone' => 'Asia/Yekaterinburg', 'retention_days' => '30',
            'bots' => "bot\nSpider\n\nbot\n123", 'allowed_hosts' => 'www.Example.org, shop.example.org',
            'custom_events' => '', 'max_new_rows' => '0',
        ]);
        same(0, $c->maxNewRows(), '0 — без ограничения');
        same('on', $c->mode());
        same('Asia/Yekaterinburg', $c->timezone());
        same(30, $c->retentionDays());
        same(['bot', 'spider', '123'], $c->bots(), 'без повторов и пустых, в нижнем регистре, строками');
        same(['example.org', 'shop.example.org'], $c->allowedHosts());
        ok(!$c->customEvents(), 'свои события выключены');
    },

    'ключи сравниваются точно' => function (): void {
        $c = new Config(['test_key' => 'abc', 'export_key' => 'xyz']);
        ok($c->isTestKey('abc'), 'верный ключ');
        ok(!$c->isTestKey('abcd'), 'неверный ключ');
        ok($c->isExportKey('xyz'), 'верный ключ выгрузки');
        same(32, strlen(Config::newKey()));
    },
];
