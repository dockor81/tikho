<?php
declare(strict_types=1);

namespace Tikho;

defined('TIKHO_CORE') || exit;

/**
 * Выгрузка и сводка. Время показывается в часовом поясе из настроек.
 */
final class Report
{
    /** Цифры по дням на странице отчёта. custom — свои события. */
    public const DAY_METRICS = ['visits', 'view', 'form', 'phone', 'messenger', 'email', 'download', 'custom'];
    /** Обращения: целевые действия посетителя. */
    public const LEADS = ['form', 'phone', 'messenger', 'email'];
    /** Названия событий для отчётов. */
    public const EVENT_LABELS = [
        'view' => 'Просмотры', 'form' => 'Заявки', 'phone' => 'Звонки', 'messenger' => 'Мессенджеры',
        'email' => 'Почта', 'download' => 'Скачивания', 'custom' => 'Свои события',
    ];
    /** Учёт приёма по дням: other — прочие отказы. */
    public const INTAKE_METRICS = ['in', 'ok', 'bot', 'wd', 'other', 'via_f', 'limit'];

    private Config $config;
    private Store $store;

    public function __construct(Config $config, Store $store)
    {
        $this->config = $config;
        $this->store = $store;
    }

    /**
     * Все счётчики и учёт приёма за период [from, to).
     *
     * @return array{timezone: string, from: string, to: string, hits: list<array<string, int|string>>, intake: list<array{hour: string, key: string, n: int}>}
     */
    public function export(int $from, int $to, bool $withTest = false): array
    {
        $hits = [];
        foreach ($this->store->hits($from, $to, $withTest) as $row) {
            $hour = $this->hour((int) $row['hr']);
            unset($row['hr']);
            $hits[] = ['hour' => $hour] + $row;
        }
        $intake = [];
        foreach ($this->store->intake($from, $to) as $row) {
            if ($withTest || !self::isTestKey($row['k'])) {
                $intake[] = ['hour' => $this->hour($row['hr']), 'key' => $row['k'], 'n' => $row['n']];
            }
        }
        return [
            'timezone' => $this->config->timezone(),
            'from' => $this->hour($from),
            'to' => $this->hour($to),
            'hits' => $hits,
            'intake' => $intake,
        ];
    }

    /**
     * Короткая сводка для проверки «работает ли»: события, визиты по каналам, учёт приёма.
     *
     * @return array{events: array<string, int>, visits_by_channel: array<string, int>, intake: array<string, int>}
     */
    public function summary(int $from, int $to, bool $withTest = false): array
    {
        [$events, $channels] = self::eventsAndVisits($this->store->sum($from, $to, $withTest, ['ev', 'val', 'ch']));
        $intake = [];
        foreach ($this->store->intake($from, $to) as $row) {
            if ($withTest || !self::isTestKey($row['k'])) {
                $intake[$row['k']] = ($intake[$row['k']] ?? 0) + $row['n'];
            }
        }
        arsort($events);
        arsort($channels);
        arsort($intake);
        return ['events' => $events, 'visits_by_channel' => $channels, 'intake' => $intake];
    }

    /**
     * Что набрала проверка: только проверочные записи и проверочный учёт приёма (test:…).
     * Нужна в режиме проверки — обычные отчёты проверочные записи не показывают.
     *
     * @return array{events: array<string, int>, visits_by_channel: array<string, int>, received: int, recorded: int}
     */
    public function testSummary(int $from, int $to): array
    {
        $rows = array_filter($this->store->sum($from, $to, true, ['test', 'ev', 'val', 'ch']), static function (array $row): bool {
            return (int) $row['test'] === 1;
        });
        [$events, $channels] = self::eventsAndVisits($rows);
        $received = 0;
        $recorded = 0;
        foreach ($this->store->intake($from, $to) as $row) {
            $received += $row['k'] === 'test:in' ? $row['n'] : 0;
            $recorded += $row['k'] === 'test:ok' ? $row['n'] : 0;
        }
        arsort($channels);
        return ['events' => $events, 'visits_by_channel' => $channels, 'received' => $received, 'recorded' => $recorded];
    }

    /**
     * Строки для показа сводки проверки: [название, значение]. Пусто — проверочных данных нет.
     *
     * @param array{events: array<string, int>, visits_by_channel: array<string, int>, received: int, recorded: int} $test
     * @return list<array{0: string, 1: string}>
     */
    public static function testLines(array $test): array
    {
        if ($test['events'] === [] && $test['received'] === 0) {
            return [];
        }
        $lines = [];
        $visits = array_sum($test['visits_by_channel']);
        $channels = [];
        foreach ($test['visits_by_channel'] as $ch => $n) {
            $channels[] = (Channel::LABELS[$ch] ?? $ch) . ' — ' . $n;
        }
        $lines[] = ['Визиты', $visits . ($channels !== [] ? ' (' . implode(', ', $channels) . ')' : '')];
        $custom = 0;
        foreach ($test['events'] as $ev => $n) {
            if (!in_array($ev, Batch::BUILT_IN, true)) {
                $custom += $n;
            }
        }
        foreach (self::EVENT_LABELS as $ev => $label) {
            $n = $ev === 'custom' ? $custom : ($test['events'][$ev] ?? 0);
            if ($n > 0) {
                $lines[] = [$label, (string) $n];
            }
        }
        $lines[] = ['Отправки', 'дошло ' . $test['received'] . ', записано ' . $test['recorded']];
        return $lines;
    }

    /**
     * События (сумма по событию) и визиты по каналам (просмотры-входы) из строк sum().
     *
     * @param iterable<array<string, int|string>> $rows
     * @return array{0: array<string, int>, 1: array<string, int>}
     */
    private static function eventsAndVisits(iterable $rows): array
    {
        $events = [];
        $channels = [];
        foreach ($rows as $row) {
            $ev = (string) $row['ev'];
            $events[$ev] = ($events[$ev] ?? 0) + (int) $row['n'];
            if ($ev === 'view' && $row['val'] === 'entry') {
                $ch = (string) $row['ch'];
                $channels[$ch] = ($channels[$ch] ?? 0) + (int) $row['n'];
            }
        }
        return [$events, $channels];
    }

    /**
     * Ответ на запрос выгрузки: даты ГГГГ-ММ-ДД в часовом поясе отчётов, format=summary — сводка.
     * Без дат — последние 30 дней.
     *
     * @return array{0: int, 1: array<string, mixed>} HTTP-код и данные
     */
    public function request(string $from, string $to, string $format, bool $withTest, int $now): array
    {
        $timezone = new \DateTimeZone($this->config->timezone());
        $today = (new \DateTimeImmutable('@' . $now))->setTimezone($timezone)->setTime(0, 0);
        $fromDate = $from === '' ? $today->modify('-30 days') : self::date($from, $timezone);
        $toDate = $to === '' ? $today : self::date($to, $timezone);
        if ($fromDate === null || $toDate === null) {
            return [400, ['error' => 'Даты from и to — в формате ГГГГ-ММ-ДД, например 2026-11-01']];
        }
        if ($toDate < $fromDate) {
            return [400, ['error' => 'Дата «to» раньше «from»']];
        }
        if ($fromDate->diff($toDate)->days > 400) {
            return [400, ['error' => 'Не больше 400 дней за раз']];
        }
        $start = $fromDate->getTimestamp();
        $end = $toDate->modify('+1 day')->getTimestamp();
        $data = $format === 'summary' ? $this->summary($start, $end, $withTest) : $this->export($start, $end, $withTest);
        foreach (['events', 'visits_by_channel', 'intake'] as $map) {
            if (($data[$map] ?? null) === [] && $format === 'summary') {
                $data[$map] = new \stdClass(); // в JSON — {} как и с данными, а не []
            }
        }
        return [200, ['period' => [$fromDate->format('Y-m-d'), $toDate->format('Y-m-d')], 'test' => $withTest] + $data];
    }

    /**
     * Цифры для страницы отчёта за последние $days дней: по дням (новые сверху), по каналам и учёт приёма.
     *
     * @return array{timezone: string, days: array<string, array<string, int>>, channels: array<string, array{visits: int, leads: int}>, intake: array<string, array<string, int>>}
     */
    public function dashboard(int $days, int $now): array
    {
        $timezone = new \DateTimeZone($this->config->timezone());
        $start = (new \DateTimeImmutable('@' . $now))->setTimezone($timezone)->setTime(0, 0)->modify('-' . max(0, $days - 1) . ' days');
        $from = $start->getTimestamp();
        $to = $now + 3600;
        $dayOf = static function (int $hour) use ($timezone): string {
            return (new \DateTimeImmutable('@' . $hour))->setTimezone($timezone)->format('Y-m-d');
        };

        $byDay = [];
        $received = [];
        for ($d = $start; $d->getTimestamp() <= $now; $d = $d->modify('+1 day')) {
            $byDay[$d->format('Y-m-d')] = array_fill_keys(self::DAY_METRICS, 0);
            $received[$d->format('Y-m-d')] = array_fill_keys(self::INTAKE_METRICS, 0);
        }

        foreach ($this->store->sum($from, $to, false, ['hr', 'ev', 'val']) as $row) {
            $day = $dayOf((int) $row['hr']);
            if (!isset($byDay[$day])) {
                continue;
            }
            $ev = (string) $row['ev'];
            $n = (int) $row['n'];
            if (in_array($ev, self::DAY_METRICS, true)) {
                $byDay[$day][$ev] += $n;
            } elseif (!in_array($ev, Batch::BUILT_IN, true)) {
                $byDay[$day]['custom'] += $n;
            }
            if ($ev === 'view' && $row['val'] === 'entry') {
                $byDay[$day]['visits'] += $n;
            }
        }

        $channels = [];
        foreach ($this->store->sum($from, $to, false, ['ev', 'val', 'ch']) as $row) {
            $ch = (string) $row['ch'];
            $channels[$ch] = $channels[$ch] ?? ['visits' => 0, 'leads' => 0];
            if ($row['ev'] === 'view' && $row['val'] === 'entry') {
                $channels[$ch]['visits'] += (int) $row['n'];
            }
            if (in_array($row['ev'], self::LEADS, true)) {
                $channels[$ch]['leads'] += (int) $row['n'];
            }
        }
        uasort($channels, static function (array $a, array $b): int {
            return [$b['visits'], $b['leads']] <=> [$a['visits'], $a['leads']];
        });

        foreach ($this->store->intake($from, $to) as $row) {
            $day = $dayOf($row['hr']);
            if (!isset($received[$day])) {
                continue;
            }
            $key = strpos($row['k'], 'bot:') === 0 ? 'bot' : $row['k'];
            if (isset($received[$day][$key]) && $key !== 'other') {
                $received[$day][$key] += $row['n'];
            }
        }
        foreach ($received as $day => $v) {
            $received[$day]['other'] = max(0, $v['in'] - $v['ok'] - $v['bot'] - $v['wd']);
        }

        krsort($byDay);
        krsort($received);
        return ['timezone' => $this->config->timezone(), 'days' => $byDay, 'channels' => $channels, 'intake' => $received];
    }

    private static function isTestKey(string $key): bool
    {
        return strpos($key, 'test:') === 0;
    }

    private static function date(string $value, \DateTimeZone $timezone): ?\DateTimeImmutable
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, $timezone);
        return ($date && $date->format('Y-m-d') === $value) ? $date : null;
    }

    private function hour(int $timestamp): string
    {
        $date = new \DateTimeImmutable('@' . $timestamp);
        return $date->setTimezone(new \DateTimeZone($this->config->timezone()))->format('Y-m-d H:i');
    }
}
