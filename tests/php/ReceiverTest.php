<?php
declare(strict_types=1);

use Tikho\Config;
use Tikho\PdoStore;
use Tikho\Receiver;
use Tikho\Report;
use Tikho\Store;

use function Tikho\Tests\body;
use function Tikho\Tests\config;
use function Tikho\Tests\moment;
use function Tikho\Tests\ok;
use function Tikho\Tests\same;
use function Tikho\Tests\stores;

use const Tikho\Tests\CHROME_WINDOWS;
use const Tikho\Tests\SAFARI_IPHONE;

/** Сумма учёта приёма по ключам за весь день. */
function intakeOf(Store $store): array
{
    $out = [];
    foreach ($store->intake(moment(0, 0), moment(23, 59)) as $row) {
        $out[$row['k']] = ($out[$row['k']] ?? 0) + $row['n'];
    }
    ksort($out);
    return $out;
}

function hitsOf(Store $store, bool $withTest = false): array
{
    return $store->hits(moment(0, 0), moment(23, 59), $withTest);
}

/** Хранилище, которое всегда падает при записи событий. */
final class BrokenStore implements Store
{
    public array $intake = [];

    public function install(): void
    {
    }

    public function addHits(array $rows): void
    {
        throw new RuntimeException('база недоступна');
    }

    public function addIntake(int $hour, array $counts): void
    {
        foreach ($counts as $k => $n) {
            $this->intake[$k] = ($this->intake[$k] ?? 0) + $n;
        }
    }

    public function intakeCount(int $hour, string $key): int
    {
        return 0;
    }

    public function existingKeys(array $keys): array
    {
        return [];
    }

    public function intakeKeysCount(int $hour, string $prefix): int
    {
        return 0;
    }

    public function hits(int $from, int $to, bool $withTest): array
    {
        return [];
    }

    public function sum(int $from, int $to, bool $withTest, array $groupBy): array
    {
        return [];
    }

    public function intake(int $from, int $to): array
    {
        return [];
    }

    public function purge(int $before): int
    {
        return 0;
    }

    public function deleteTest(): int
    {
        return 0;
    }
}

return [
    'просмотр записывается без IP и строки браузера, время округляется до часа' => function (): void {
        foreach (stores() as $driver => $store) {
            $receiver = new Receiver(config(), $store);
            $status = $receiver->handle(
                body(['p' => '/price', 'r' => 'yandex.ru', 'u' => ['yandex', 'cpc', 'zima', '', ''], 'e' => [['view'], ['s25']]]),
                SAFARI_IPHONE,
                'https://example.org',
                moment()
            );
            same(204, $status, $driver);
            $hits = hitsOf($store);
            same(2, count($hits), $driver);
            $view = $hits[1]['ev'] === 'view' ? $hits[1] : $hits[0];
            same(moment(12, 0) - 56, $view['hr'], "$driver: начало часа");
            same('/price', $view['page']);
            same('ad', $view['ch']);
            same('yandex.ru', $view['src']);
            same('yandex', $view['us']);
            same('zima', $view['uc']);
            same('mobile', $view['dev']);
            same('ios', $view['os']);
            same('safari', $view['br']);
            same(0, $view['test']);
            same(1, $view['n']);
            foreach ($view as $value) {
                ok(strpos((string) $value, 'Mozilla') === false, 'строка браузера не сохраняется');
            }
            same(['ev' => 2, 'in' => 1, 'ok' => 1, 'rows' => 2, 'via_b' => 1], intakeOf($store), $driver);
        }
    },

    'одинаковые события в один час складываются в одну строку' => function (): void {
        foreach (stores() as $driver => $store) {
            $receiver = new Receiver(config(), $store);
            for ($i = 0; $i < 3; $i++) {
                $receiver->handle(body(['p' => '/', 'e' => [['view']]]), CHROME_WINDOWS, '', moment(12, 10 + $i));
            }
            $receiver->handle(body(['p' => '/', 'e' => [['view'], ['view']]]), CHROME_WINDOWS, '', moment(12, 50));
            $receiver->handle(body(['p' => '/', 'e' => [['view']]]), CHROME_WINDOWS, '', moment(13, 5));
            $hits = hitsOf($store);
            same(2, count($hits), "$driver: две строки — два часа");
            same(5, $hits[0]['n'], "$driver: пять просмотров в 12:00");
            same(1, $hits[1]['n'], "$driver: один в 13:00");
            same('direct', $hits[0]['ch']);
        }
    },

    'роботы, автоматические браузеры и мусор попадают только в учёт приёма' => function (): void {
        foreach (stores() as $driver => $store) {
            $receiver = new Receiver(config(), $store);
            $t = moment();
            same(204, $receiver->handle(body(['e' => [['view']]]), 'Mozilla/5.0 (compatible; YandexRenderResourcesBot/1.0)', '', $t));
            same(204, $receiver->handle(body(['wd' => 1, 'p' => '/kontakty']), CHROME_WINDOWS, '', $t));
            same(400, $receiver->handle('', CHROME_WINDOWS, '', $t));
            same(400, $receiver->handle(str_repeat('x', 20000), CHROME_WINDOWS, '', $t));
            same(400, $receiver->handle('{не json', CHROME_WINDOWS, '', $t));
            same(400, $receiver->handle(body(['e' => [['view']]]), '', '', $t));
            same(400, $receiver->handle(body(['e' => [['Bad-Name']]]), CHROME_WINDOWS, '', $t));
            same([], hitsOf($store), "$driver: ничего не записано");
            same([
                'body' => 2, 'bot:yandexrenderresourcesbot' => 1, 'in' => 7, 'json' => 1, 'noev' => 1,
                'ua0' => 1, 'wd' => 1, 'wdp:/kontakty' => 1,
            ], intakeOf($store), $driver);
        }
    },

    'режимы: выключен, проверка, для всех' => function (): void {
        foreach (stores() as $driver => $store) {
            $t = moment();
            $off = new Receiver(config(['mode' => 'off']), $store);
            same(204, $off->handle(body(['e' => [['view']]]), CHROME_WINDOWS, '', $t));

            $test = new Receiver(config(['mode' => 'test']), $store);
            same(403, $test->handle(body(['e' => [['view']]]), CHROME_WINDOWS, '', $t), 'без ключа');
            same(403, $test->handle(body(['k' => 'ne-tot', 'e' => [['view']]]), CHROME_WINDOWS, '', $t), 'чужой ключ');
            same(204, $test->handle(body(['k' => 'proverka', 'e' => [['view']]]), CHROME_WINDOWS, '', $t), 'верный ключ');

            $on = new Receiver(config(['mode' => 'on']), $store);
            same(204, $on->handle(body(['e' => [['view']]]), CHROME_WINDOWS, '', $t));
            same(204, $on->handle(body(['k' => 'proverka', 'e' => [['view']]]), CHROME_WINDOWS, '', $t));

            $all = hitsOf($store, true);
            same(2, count($all), $driver);
            $byTest = [];
            foreach ($all as $row) {
                $byTest[$row['test']] = $row['n'];
            }
            ksort($byTest);
            same([0 => 1, 1 => 2], $byTest, "$driver: проверочные записи помечены test=1");
            same(1, count(hitsOf($store, false)), "$driver: в обычной выгрузке проверочных нет");
            same([
                'ev' => 1, 'in' => 4, 'notest' => 2, 'off' => 1, 'ok' => 1, 'rows' => 1,
                'test:ev' => 2, 'test:in' => 2, 'test:ok' => 2, 'test:rows' => 1, 'test:via_b' => 2, 'via_b' => 1,
            ], intakeOf($store), "$driver: проверочные отправки — отдельными строками учёта приёма");
            $test = (new Report(config(), $store))->testSummary(moment(0, 0), moment(23, 59));
            same(['view' => 2], $test['events'], "$driver: сводка проверки");
            same([2, 2], [$test['received'], $test['recorded']]);
            same(['Визиты', '0'], Report::testLines($test)[0], 'входов среди проверочных просмотров нет');
            same(6, $store->deleteTest(), "$driver: удалены строка проверочных записей и пять строк проверочного учёта приёма");
            same(1, count(hitsOf($store, true)), "$driver: обычные остались");
            same(['ev' => 1, 'in' => 4, 'notest' => 2, 'off' => 1, 'ok' => 1, 'rows' => 1, 'via_b' => 1], intakeOf($store), "$driver: рабочий учёт приёма не тронут");
            same([], Report::testLines((new Report(config(), $store))->testSummary(moment(0, 0), moment(23, 59))), 'после удаления сводка пуста');
        }
    },

    'чужие сайты отсекаются, если задан список своих' => function (): void {
        foreach (stores() as $driver => $store) {
            $receiver = new Receiver(config(['allowed_hosts' => ['example.org']]), $store);
            $t = moment();
            same(204, $receiver->handle(body(['e' => [['view']]]), CHROME_WINDOWS, 'https://www.example.org', $t));
            same(403, $receiver->handle(body(['e' => [['view']]]), CHROME_WINDOWS, 'https://other.example', $t));
            same(204, $receiver->handle(body(['e' => [['view']]]), CHROME_WINDOWS, '', $t), 'без заголовка Origin пропускаем');
            same(['ev' => 2, 'in' => 3, 'ok' => 2, 'origin' => 1, 'rows' => 1, 'via_b' => 2], intakeOf($store), $driver);
        }
    },

    'лимит событий и запасной способ отправки' => function (): void {
        foreach (stores() as $driver => $store) {
            $receiver = new Receiver(config(['max_events' => 3]), $store);
            same(204, $receiver->handle(body(['m' => 'f', 'e' => array_fill(0, 5, ['s25'])]), CHROME_WINDOWS, '', moment()));
            same(3, hitsOf($store)[0]['n'], $driver);
            same(['cap' => 1, 'ev' => 3, 'in' => 1, 'ok' => 1, 'rows' => 1, 'via_f' => 1], intakeOf($store), $driver);
        }
    },

    'автоматический браузер считается только с верным ключом проверки' => function (): void {
        foreach (stores() as $driver => $store) {
            $receiver = new Receiver(config(['mode' => 'on']), $store);
            $t = moment();
            same(204, $receiver->handle(body(['wd' => 1, 'k' => 'staryi', 'p' => '/', 'e' => [['view', 'entry']]]), CHROME_WINDOWS, '', $t));
            same([], hitsOf($store, true), "$driver: с неверным ключом — ни в цифры, ни в проверку");
            same(1, intakeOf($store)['wd'], $driver);
            same(204, $receiver->handle(body(['wd' => 1, 'k' => 'proverka', 'p' => '/', 'e' => [['view', 'entry']]]), CHROME_WINDOWS, '', $t));
            $rows = hitsOf($store, true);
            same([1, 1], [count($rows), $rows[0]['test']], "$driver: с верным ключом — как проверка");
            same([], hitsOf($store, false), "$driver: в обычных цифрах пусто");
        }
    },

    'номера кампаний в метках рекламы остаются, в метках рассылок — скрываются' => function (): void {
        foreach (stores() as $driver => $store) {
            $receiver = new Receiver(config(), $store);
            $t = moment();
            $receiver->handle(body(['p' => '/', 'u' => ['yandex', 'cpc', '1234567', '16123456789', 'kran 80000000000'], 'e' => [['view', 'entry']]]), CHROME_WINDOWS, '', $t);
            $receiver->handle(body(['p' => '/', 'u' => ['sender', 'email', 'noyabr', 'sub1234567', ''], 'e' => [['view', 'entry']]]), CHROME_WINDOWS, '', $t);
            $byChannel = [];
            foreach (hitsOf($store) as $r) {
                $byChannel[$r['ch']] = [$r['uc'], $r['uco'], $r['ut']];
            }
            same(['1234567', '16123456789', 'kran (скрыто)'], $byChannel['ad'], "$driver: реклама — номера остались, телефон скрыт");
            same(['noyabr', 'sub(скрыто)', ''], $byChannel['email'], "$driver: рассылка — ID подписчика скрыт");
        }
    },

    'потолок новых строк: повторы считаются всегда, новое сверх потолка — в «(другое)»' => function (): void {
        foreach (stores() as $driver => $store) {
            $receiver = new Receiver(config(['max_new_rows' => 2]), $store);
            $t = moment(12, 10);
            same(204, $receiver->handle(body(['p' => '/', 'e' => [['view', 'entry'], ['download', 'a.pdf']]]), CHROME_WINDOWS, '', $t));
            // Потолок 2 исчерпан. Накрутка уникальными файлами не отклоняется, а сводится в одну строку.
            for ($i = 0; $i < 30; $i++) {
                same(204, $receiver->handle(body(['p' => '/x' . $i, 'e' => [['download', 'f' . $i . '.pdf']]]), CHROME_WINDOWS, '', $t), "$driver: без отказа");
            }
            // Настоящий посетитель на известной странице считается как обычно.
            same(204, $receiver->handle(body(['p' => '/', 'e' => [['view', 'entry']]]), CHROME_WINDOWS, '', $t));
            $rows = hitsOf($store);
            same(3, count($rows), "$driver: строк всего 3 — две настоящие и одна «(другое)»");
            $byKey = [];
            foreach ($rows as $r) {
                $byKey[$r['ev'] . '|' . $r['val'] . '|' . $r['page']] = $r['n'];
            }
            same(2, $byKey['view|entry|/'], "$driver: повтор известной строки посчитан");
            same(30, $byKey['download|(другое)|(другое)'], "$driver: накрутка сведена в одну строку");
            $intake = intakeOf($store);
            same([2, 30], [$intake['rows'], $intake['limit']], "$driver: учёт приёма показывает сведённое");
            // Новый час — новый потолок.
            $receiver->handle(body(['p' => '/new', 'e' => [['view', 'entry']]]), CHROME_WINDOWS, '', moment(13, 5));
            same(1, $store->hits(moment(13, 0) - 56, moment(14, 0), false)[0]['n']);
            same('/new', $store->hits(moment(13, 0) - 56, moment(14, 0), false)[0]['page']);
        }
    },

    'имён роботов и страниц автоматических браузеров за час — не больше 20' => function (): void {
        foreach (stores() as $driver => $store) {
            $receiver = new Receiver(config(), $store);
            $t = moment();
            for ($i = 0; $i < 25; $i++) {
                $receiver->handle(body(['e' => [['view']]]), 'Mozilla/5.0 (compatible; Fake' . $i . 'Bot/1.0)', '', $t);
                $receiver->handle(body(['wd' => 1, 'p' => '/random-' . $i]), CHROME_WINDOWS, '', $t);
            }
            $intake = intakeOf($store);
            $bots = array_filter(array_keys($intake), static function ($k) { return strpos($k, 'bot:') === 0; });
            $pages = array_filter(array_keys($intake), static function ($k) { return strpos($k, 'wdp:') === 0; });
            same(21, count($bots), "$driver: 20 имён и bot:other");
            same(5, $intake['bot:other'], $driver);
            same(21, count($pages), "$driver: 20 страниц и wdp:other");
            same(25, $intake['wd'], "$driver: все автоматические браузеры посчитаны");
            // Известное имя продолжает считаться отдельно.
            $receiver->handle(body(['e' => [['view']]]), 'Mozilla/5.0 (compatible; Fake0Bot/1.0)', '', $t);
            same(2, intakeOf($store)['bot:fake0bot'], $driver);
        }
    },

    'ошибка базы видна в учёте приёма' => function (): void {
        $store = new BrokenStore();
        $receiver = new Receiver(config(), $store);
        same(500, $receiver->handle(body(['e' => [['view']]]), CHROME_WINDOWS, '', moment()));
        same(['in' => 1, 'dberr' => 1], $store->intake);
    },

    'очистка удаляет данные старше срока хранения' => function (): void {
        foreach (stores() as $driver => $store) {
            $receiver = new Receiver(config(['retention_days' => 2]), $store);
            $receiver->handle(body(['e' => [['view']]]), CHROME_WINDOWS, '', moment(10, 0, 22));
            $receiver->handle(body(['e' => [['view']]]), CHROME_WINDOWS, '', moment(10, 0, 24));
            $removed = $receiver->cleanup(moment(12, 0, 25));
            same(6, $removed, "$driver: за 22-е — строка событий и пять строк учёта приёма (in, ok, ev, rows, via_b)");
            same(1, count($store->hits(moment(0, 0, 1), moment(0, 0, 30), true)), $driver);
        }
    },

    'выгрузка: время в часовом поясе из настроек' => function (): void {
        foreach (stores() as $driver => $store) {
            $config = config(['timezone' => 'Asia/Yekaterinburg']);
            (new Receiver($config, $store))->handle(body(['p' => '/', 'e' => [['view', 'entry'], ['phone', '4567']]]), CHROME_WINDOWS, '', moment(23, 30, 24));
            (new Receiver($config, $store))->handle(body(['p' => '/about', 'e' => [['view']]]), CHROME_WINDOWS, '', moment(23, 40, 24));
            $report = new Report($config, $store);
            $export = $report->export(moment(0, 0, 24), moment(0, 0, 26));
            same('Asia/Yekaterinburg', $export['timezone']);
            same('2026-11-25 04:00', $export['hits'][0]['hour'], "$driver: 23:00 UTC = 04:00 по Екатеринбургу");
            ok(!isset($export['hits'][0]['hr']), 'секунды Unix в выгрузке не нужны');
            same('2026-11-25 04:00', $export['intake'][0]['hour']);

            $summary = $report->summary(moment(0, 0, 24), moment(0, 0, 26));
            ksort($summary['events']);
            same(['phone' => 1, 'view' => 2], $summary['events'], $driver);
            same(['direct' => 1], $summary['visits_by_channel'], 'визит — только вход');
            same([['ev' => 'phone', 'n' => 1], ['ev' => 'view', 'n' => 2]], $store->sum(moment(0, 0, 24), moment(0, 0, 26), false, ['ev']));
            same([['n' => 3]], $store->sum(moment(0, 0, 24), moment(0, 0, 26), false, []), 'итог без группировки');
            same([], $store->sum(moment(0, 0, 1), moment(0, 0, 2), false, []), 'пустой период');
            same(2, $summary['intake']['ok']);
        }
    },
];
