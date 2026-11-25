<?php
declare(strict_types=1);

use Tikho\Receiver;
use Tikho\Report;

use function Tikho\Tests\body;
use function Tikho\Tests\config;
use function Tikho\Tests\moment;
use function Tikho\Tests\same;
use function Tikho\Tests\stores;

use const Tikho\Tests\CHROME_WINDOWS;

return [
    'страница отчёта: по дням, по каналам, учёт приёма' => function (): void {
        foreach (stores() as $driver => $store) {
            $config = config(['timezone' => 'Europe/Moscow']);
            $receiver = new Receiver($config, $store);
            // 24.11 по Москве: визит из рекламы, звонок на второй странице, своё событие.
            $receiver->handle(body(['p' => '/', 'u' => ['yandex', 'cpc', '', '', ''], 'e' => [['view', 'entry']]]), CHROME_WINDOWS, '', moment(10, 0, 24));
            $receiver->handle(body(['p' => '/price', 'u' => ['yandex', 'cpc', '', '', ''], 'e' => [['view'], ['phone', '1234'], ['callback']]]), CHROME_WINDOWS, '', moment(10, 5, 24));
            // 25.11: прямой визит с заявкой, робот.
            $receiver->handle(body(['p' => '/', 'e' => [['view', 'entry'], ['form', 'request']]]), CHROME_WINDOWS, '', moment(9, 0, 25));
            $receiver->handle(body(['e' => [['view', 'entry']]]), 'YandexBot/3.0', '', moment(9, 10, 25));

            $data = (new Report($config, $store))->dashboard(3, moment(12, 0, 25));
            same(['2026-11-25', '2026-11-24', '2026-11-23'], array_keys($data['days']), "$driver: новые дни сверху");
            same(['visits' => 1, 'view' => 2, 'form' => 0, 'phone' => 1, 'messenger' => 0, 'email' => 0, 'download' => 0, 'custom' => 1],
                $data['days']['2026-11-24'], $driver);
            same(1, $data['days']['2026-11-25']['form']);
            same(['ad' => ['visits' => 1, 'leads' => 1], 'direct' => ['visits' => 1, 'leads' => 1]], $data['channels'], $driver);
            same(['in' => 2, 'ok' => 1, 'bot' => 1, 'wd' => 0, 'other' => 0, 'via_f' => 0, 'limit' => 0], $data['intake']['2026-11-25'], $driver);
            same(0, $data['intake']['2026-11-23']['in']);
        }
    },

    'запрос выгрузки: даты, сводка, ошибки' => function (): void {
        foreach (stores() as $driver => $store) {
            $config = config(['timezone' => 'Europe/Moscow']);
            (new Receiver($config, $store))->handle(body(['e' => [['view', 'entry']]]), CHROME_WINDOWS, '', moment(10, 0, 20));
            $report = new Report($config, $store);
            $now = moment(12, 0, 25);

            [$status, $data] = $report->request('', '', '', false, $now);
            same(200, $status, $driver);
            same(['2026-10-26', '2026-11-25'], $data['period'], 'без дат — последние 30 дней');
            same(1, count($data['hits']));

            [, $data] = $report->request('2026-11-21', '2026-11-25', 'summary', false, $now);
            same([], $data['visits_by_channel'], 'визит 20-го не попал в период');

            same(400, $report->request('2026-11-25', '2026-11-01', '', false, $now)[0], 'to раньше from');
            same(400, $report->request('2024-01-01', '2026-01-01', '', false, $now)[0], 'больше 400 дней');
            same(['2026-10-26', '2026-11-25'], $report->request('2026-02-30', 'вчера', '', false, $now)[1]['period'], 'неверные даты — по умолчанию');
        }
    },
];
