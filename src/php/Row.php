<?php
declare(strict_types=1);

namespace Tikho;

defined('TIKHO_CORE') || exit;

/**
 * Строка счётчика: набор признаков (Store::COLUMNS) и число n.
 */
final class Row
{
    /** Ключ строки — хеш всех признаков: одинаковые события в один час складываются в одну строку. */
    public static function key(array $row): string
    {
        $parts = [];
        foreach (Store::COLUMNS as $column) {
            $parts[] = (string) ($row[$column] ?? '');
        }
        return sha1(implode("\x1F", $parts));
    }

    /**
     * Проверяет список полей для группировки: только признаки из Store::COLUMNS.
     *
     * @param list<string> $groupBy
     * @return list<string>
     */
    public static function groupColumns(array $groupBy): array
    {
        $out = [];
        foreach ($groupBy as $column) {
            if (!in_array($column, Store::COLUMNS, true)) {
                throw new \InvalidArgumentException('Нельзя группировать по полю ' . $column);
            }
            $out[] = $column;
        }
        return array_values(array_unique($out));
    }
}
