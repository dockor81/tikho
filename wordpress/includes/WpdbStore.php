<?php
declare(strict_types=1);

namespace Tikho\WordPress;

use Tikho\Row;
use Tikho\Store;

defined('ABSPATH') || exit;

/**
 * Хранилище в базе WordPress через $wpdb. Работает и в облегчённом режиме WordPress (SHORTINIT).
 */
final class WpdbStore implements Store
{
    /** @var \wpdb */
    private $db;
    private string $hitsTable;
    private string $intakeTable;

    /** @param \wpdb $db */
    public function __construct($db)
    {
        $this->db = $db;
        $this->hitsTable = $db->prefix . 'tikho_hits';
        $this->intakeTable = $db->prefix . 'tikho_intake';
    }

    public function install(): void
    {
        $charset = $this->db->get_charset_collate();
        $text = static function (int $length): string {
            return "VARCHAR($length) NOT NULL DEFAULT ''";
        };
        $h = $this->hitsTable;
        $this->run("CREATE TABLE IF NOT EXISTS $h (
            k CHAR(40) NOT NULL,
            hr INT UNSIGNED NOT NULL,
            ev VARCHAR(32) NOT NULL DEFAULT '',
            val {$text(100)}, page {$text(255)}, ch {$text(16)}, src {$text(100)},
            us {$text(100)}, um {$text(100)}, uc {$text(100)}, uco {$text(100)}, ut {$text(100)},
            dev {$text(8)}, os {$text(10)}, br {$text(10)},
            test TINYINT UNSIGNED NOT NULL DEFAULT 0,
            n INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (k),
            KEY {$h}_hr (hr)
        ) $charset");
        $this->run("CREATE TABLE IF NOT EXISTS {$this->intakeTable} (
            hr INT UNSIGNED NOT NULL,
            k VARCHAR(191) NOT NULL DEFAULT '',
            n INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (hr, k)
        ) $charset");
    }

    /** Удаляет таблицы — при удалении плагина. */
    public function uninstall(): void
    {
        $this->run("DROP TABLE IF EXISTS {$this->hitsTable}");
        $this->run("DROP TABLE IF EXISTS {$this->intakeTable}");
    }

    public function addHits(array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $columns = array_merge(['k'], self::COLUMNS, ['n']);
        $placeholders = [];
        $values = [];
        foreach ($rows as $row) {
            $one = ['%s'];
            $values[] = Row::key($row);
            foreach (self::COLUMNS as $column) {
                $isNumber = $column === 'hr' || $column === 'test';
                $one[] = $isNumber ? '%d' : '%s';
                $values[] = $isNumber ? (int) ($row[$column] ?? 0) : (string) ($row[$column] ?? '');
            }
            $one[] = '%d';
            $values[] = (int) ($row['n'] ?? 1);
            $placeholders[] = '(' . implode(', ', $one) . ')';
        }
        $sql = 'INSERT INTO ' . $this->hitsTable . ' (' . implode(', ', $columns) . ') VALUES '
            . implode(', ', $placeholders) . ' ON DUPLICATE KEY UPDATE n = n + VALUES(n)';
        $this->run($this->db->prepare($sql, $values));
    }

    public function addIntake(int $hour, array $counts): void
    {
        if ($counts === []) {
            return;
        }
        $placeholders = [];
        $values = [];
        foreach ($counts as $key => $n) {
            $placeholders[] = '(%d, %s, %d)';
            array_push($values, $hour, substr((string) $key, 0, 191), (int) $n);
        }
        $sql = 'INSERT INTO ' . $this->intakeTable . ' (hr, k, n) VALUES ' . implode(', ', $placeholders)
            . ' ON DUPLICATE KEY UPDATE n = n + VALUES(n)';
        $this->run($this->db->prepare($sql, $values));
    }

    public function existingKeys(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $sql = 'SELECT k FROM ' . $this->hitsTable . ' WHERE k IN (' . implode(', ', array_fill(0, count($keys), '%s')) . ')';
        $found = $this->db->get_col($this->db->prepare($sql, array_values($keys))); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        return array_map('strval', is_array($found) ? $found : []);
    }

    public function intakeKeysCount(int $hour, string $prefix): int
    {
        return (int) $this->db->get_var($this->db->prepare(
            'SELECT COUNT(*) FROM ' . $this->intakeTable . ' WHERE hr = %d AND k LIKE %s',
            $hour,
            $this->db->esc_like($prefix) . '%'
        ));
    }

    public function intakeCount(int $hour, string $key): int
    {
        return (int) $this->db->get_var($this->db->prepare(
            'SELECT n FROM ' . $this->intakeTable . ' WHERE hr = %d AND k = %s',
            $hour,
            $key
        ));
    }

    public function hits(int $from, int $to, bool $withTest): array
    {
        $sql = 'SELECT ' . implode(', ', self::COLUMNS) . ', n FROM ' . $this->hitsTable
            . ' WHERE hr >= %d AND hr < %d' . ($withTest ? '' : ' AND test = 0') . ' ORDER BY hr, ev, page, ch';
        return $this->typed($this->select($this->db->prepare($sql, $from, $to)));
    }

    public function sum(int $from, int $to, bool $withTest, array $groupBy): array
    {
        $columns = Row::groupColumns($groupBy);
        $select = $columns === [] ? '' : implode(', ', $columns) . ', ';
        $sql = 'SELECT ' . $select . 'SUM(n) AS n FROM ' . $this->hitsTable
            . ' WHERE hr >= %d AND hr < %d' . ($withTest ? '' : ' AND test = 0')
            . ($columns === [] ? '' : ' GROUP BY ' . implode(', ', $columns) . ' ORDER BY ' . implode(', ', $columns));
        $rows = array_filter($this->select($this->db->prepare($sql, $from, $to)), static function (array $row): bool {
            return $row['n'] !== null;
        });
        return $this->typed(array_values($rows));
    }

    public function intake(int $from, int $to): array
    {
        $rows = $this->select($this->db->prepare(
            'SELECT hr, k, n FROM ' . $this->intakeTable . ' WHERE hr >= %d AND hr < %d ORDER BY hr, k',
            $from,
            $to
        ));
        $out = [];
        foreach ($rows as $row) {
            $out[] = ['hr' => (int) $row['hr'], 'k' => (string) $row['k'], 'n' => (int) $row['n']];
        }
        return $out;
    }

    public function purge(int $before): int
    {
        $removed = 0;
        foreach ([$this->hitsTable, $this->intakeTable] as $table) {
            $removed += (int) $this->run($this->db->prepare("DELETE FROM $table WHERE hr < %d", $before));
        }
        return $removed;
    }

    public function deleteTest(): int
    {
        return (int) $this->run('DELETE FROM ' . $this->hitsTable . ' WHERE test = 1')
            + (int) $this->run('DELETE FROM ' . $this->intakeTable . " WHERE k LIKE 'test:%'");
    }

    /** @return int|bool */
    private function run(string $sql)
    {
        $result = $this->db->query($sql); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- запрос подготовлен выше
        if ($result === false) {
            throw new \RuntimeException('Ошибка базы: ' . $this->db->last_error);
        }
        return $result;
    }

    /** @return list<array<string, mixed>> */
    private function select(string $sql): array
    {
        $rows = $this->db->get_results($sql, ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        if (!is_array($rows)) {
            throw new \RuntimeException('Ошибка базы: ' . $this->db->last_error);
        }
        return $rows;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, int|string>>
     */
    private function typed(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            foreach ($row as $column => $value) {
                $row[$column] = in_array($column, ['hr', 'test', 'n'], true) ? (int) $value : (string) $value;
            }
            $out[] = $row;
        }
        return $out;
    }
}
