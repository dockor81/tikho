<?php
declare(strict_types=1);

namespace Tikho;

/**
 * Выгрузка и сводка. Время показывается в часовом поясе из настроек.
 */
final class Report
{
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
            $intake[] = ['hour' => $this->hour($row['hr']), 'key' => $row['k'], 'n' => $row['n']];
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
        $events = [];
        $channels = [];
        foreach ($this->store->sum($from, $to, $withTest, ['ev', 'val', 'ch']) as $row) {
            $ev = (string) $row['ev'];
            $events[$ev] = ($events[$ev] ?? 0) + (int) $row['n'];
            if ($ev === 'view' && $row['val'] === 'entry') {
                $ch = (string) $row['ch'];
                $channels[$ch] = ($channels[$ch] ?? 0) + (int) $row['n'];
            }
        }
        $intake = [];
        foreach ($this->store->intake($from, $to) as $row) {
            $intake[$row['k']] = ($intake[$row['k']] ?? 0) + $row['n'];
        }
        arsort($events);
        arsort($channels);
        arsort($intake);
        return ['events' => $events, 'visits_by_channel' => $channels, 'intake' => $intake];
    }

    private function hour(int $timestamp): string
    {
        $date = new \DateTimeImmutable('@' . $timestamp);
        return $date->setTimezone(new \DateTimeZone($this->config->timezone()))->format('Y-m-d H:i');
    }
}
