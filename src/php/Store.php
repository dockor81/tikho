<?php
declare(strict_types=1);

namespace Tikho;

defined('TIKHO_CORE') || exit;

/**
 * Хранилище. В нём нет записей о посетителях — только счётчики «сколько» по часам.
 *
 * hits   — сколько раз было событие с данным набором признаков в данный час;
 * intake — учёт приёма: сколько отправок пришло и почему отсеяно, по часам.
 */
interface Store
{
    /** Признаки строки счётчика. hr — начало часа в UTC (секунды Unix). */
    public const COLUMNS = ['hr', 'ev', 'val', 'page', 'ch', 'src', 'us', 'um', 'uc', 'uco', 'ut', 'dev', 'os', 'br', 'test'];

    /** Создаёт таблицы, если их нет. */
    public function install(): void;

    /**
     * Прибавляет счётчики событий.
     *
     * @param list<array<string, int|string>> $rows строки с полями COLUMNS и n
     */
    public function addHits(array $rows): void;

    /**
     * Прибавляет счётчики учёта приёма за час.
     *
     * @param array<string, int> $counts ключ → сколько
     */
    public function addIntake(int $hour, array $counts): void;

    /**
     * Какие из ключей строк (Row::key) уже есть в базе.
     *
     * @param list<string> $keys
     * @return list<string>
     */
    public function existingKeys(array $keys): array;

    /** Сколько разных ключей учёта приёма с этим началом (например, «bot:») за час. */
    public function intakeKeysCount(int $hour, string $prefix): int;

    /** Значение одного счётчика учёта приёма за час (0, если его нет). */
    public function intakeCount(int $hour, string $key): int;

    /**
     * Счётчики событий за период [from, to).
     *
     * @return list<array<string, int|string>>
     */
    public function hits(int $from, int $to, bool $withTest): array;

    /**
     * Суммы счётчиков за период [from, to) с группировкой по признакам — для сводок и админки.
     * Пример: sum($from, $to, false, ['hr', 'ev']) → [['hr' => …, 'ev' => 'view', 'n' => 12], …]
     *
     * @param list<string> $groupBy поля из COLUMNS
     * @return list<array<string, int|string>>
     */
    public function sum(int $from, int $to, bool $withTest, array $groupBy): array;

    /**
     * Учёт приёма за период [from, to).
     *
     * @return list<array{hr: int, k: string, n: int}>
     */
    public function intake(int $from, int $to): array;

    /** Удаляет данные старше $before. Возвращает число удалённых строк. */
    public function purge(int $before): int;

    /** Удаляет проверочные записи (test = 1) и проверочный учёт приёма (test:…). Возвращает число удалённых строк. */
    public function deleteTest(): int;
}
