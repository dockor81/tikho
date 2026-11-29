<?php
declare(strict_types=1);

namespace Tikho;

defined('TIKHO_CORE') || exit;

/**
 * Хранилище на PDO: SQLite (файл на обычном хостинге) или MySQL/MariaDB.
 */
final class PdoStore implements Store
{
    private \PDO $pdo;
    private bool $mysql;
    private string $hitsTable;
    private string $intakeTable;

    public function __construct(\PDO $pdo, string $prefix = 'tikho_')
    {
        if (!preg_match('/^[A-Za-z0-9_]{0,32}$/', $prefix)) {
            throw new \InvalidArgumentException('Префикс таблиц: латиница, цифры и _');
        }
        $driver = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        if ($driver !== 'sqlite' && $driver !== 'mysql') {
            throw new \InvalidArgumentException('Поддерживаются SQLite и MySQL, а не ' . $driver);
        }
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->pdo = $pdo;
        $this->mysql = $driver === 'mysql';
        $this->hitsTable = $prefix . 'hits';
        $this->intakeTable = $prefix . 'intake';
    }

    /** Хранилище в файле SQLite. Папка с файлом должна быть доступна на запись и закрыта от скачивания. */
    public static function sqlite(string $file, string $prefix = 'tikho_'): self
    {
        $pdo = new \PDO('sqlite:' . $file, null, null, [\PDO::ATTR_TIMEOUT => 5]);
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA synchronous = NORMAL');
        return new self($pdo, $prefix);
    }

    public function install(): void
    {
        $h = $this->hitsTable;
        $i = $this->intakeTable;
        if ($this->mysql) {
            $text = static function (int $length): string {
                return "VARCHAR($length) NOT NULL DEFAULT ''";
            };
            $this->pdo->exec("CREATE TABLE IF NOT EXISTS $h (
                k CHAR(40) CHARACTER SET ascii NOT NULL,
                hr INT UNSIGNED NOT NULL,
                ev VARCHAR(32) NOT NULL,
                val {$text(100)}, page {$text(255)}, ch {$text(16)}, src {$text(100)},
                us {$text(100)}, um {$text(100)}, uc {$text(100)}, uco {$text(100)}, ut {$text(100)},
                dev {$text(8)}, os {$text(10)}, br {$text(10)},
                test TINYINT UNSIGNED NOT NULL DEFAULT 0,
                n INT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (k),
                KEY {$h}_hr (hr)
            ) DEFAULT CHARSET = utf8mb4");
            $this->pdo->exec("CREATE TABLE IF NOT EXISTS $i (
                hr INT UNSIGNED NOT NULL,
                k VARCHAR(191) NOT NULL,
                n INT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (hr, k)
            ) DEFAULT CHARSET = utf8mb4");
            return;
        }
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS $h (
            k TEXT NOT NULL PRIMARY KEY,
            hr INTEGER NOT NULL,
            ev TEXT NOT NULL,
            val TEXT NOT NULL DEFAULT '', page TEXT NOT NULL DEFAULT '', ch TEXT NOT NULL DEFAULT '',
            src TEXT NOT NULL DEFAULT '', us TEXT NOT NULL DEFAULT '', um TEXT NOT NULL DEFAULT '',
            uc TEXT NOT NULL DEFAULT '', uco TEXT NOT NULL DEFAULT '', ut TEXT NOT NULL DEFAULT '',
            dev TEXT NOT NULL DEFAULT '', os TEXT NOT NULL DEFAULT '', br TEXT NOT NULL DEFAULT '',
            test INTEGER NOT NULL DEFAULT 0,
            n INTEGER NOT NULL DEFAULT 0
        )");
        $this->pdo->exec("CREATE INDEX IF NOT EXISTS {$h}_hr ON $h (hr)");
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS $i (
            hr INTEGER NOT NULL,
            k TEXT NOT NULL,
            n INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY (hr, k)
        )");
    }

    public function addHits(array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $columns = array_merge(['k'], self::COLUMNS, ['n']);
        $sql = 'INSERT INTO ' . $this->hitsTable . ' (' . implode(', ', $columns) . ') VALUES ('
            . implode(', ', array_fill(0, count($columns), '?')) . ') '
            . ($this->mysql ? 'ON DUPLICATE KEY UPDATE n = n + VALUES(n)' : 'ON CONFLICT (k) DO UPDATE SET n = n + excluded.n');

        $this->transaction(function () use ($sql, $rows): void {
            $statement = $this->pdo->prepare($sql);
            foreach ($rows as $row) {
                $values = [Row::key($row)];
                foreach (self::COLUMNS as $column) {
                    $values[] = $row[$column] ?? '';
                }
                $values[] = (int) ($row['n'] ?? 1);
                $statement->execute($values);
            }
        });
    }

    public function addIntake(int $hour, array $counts): void
    {
        if ($counts === []) {
            return;
        }
        $sql = 'INSERT INTO ' . $this->intakeTable . ' (hr, k, n) VALUES (?, ?, ?) '
            . ($this->mysql ? 'ON DUPLICATE KEY UPDATE n = n + VALUES(n)' : 'ON CONFLICT (hr, k) DO UPDATE SET n = n + excluded.n');

        $this->transaction(function () use ($sql, $hour, $counts): void {
            $statement = $this->pdo->prepare($sql);
            foreach ($counts as $key => $n) {
                $statement->execute([$hour, Text::cut((string) $key, 191), (int) $n]);
            }
        });
    }

    public function existingKeys(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $statement = $this->pdo->prepare('SELECT k FROM ' . $this->hitsTable . ' WHERE k IN ('
            . implode(', ', array_fill(0, count($keys), '?')) . ')');
        $statement->execute(array_values($keys));
        return array_map('strval', $statement->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function intakeKeysCount(int $hour, string $prefix): int
    {
        // Сравнение начала строки вместо LIKE: одинаково в SQLite и MySQL, без особых символов.
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM ' . $this->intakeTable
            . ' WHERE hr = ? AND SUBSTR(k, 1, ' . strlen($prefix) . ') = ?');
        $statement->execute([$hour, $prefix]);
        return (int) $statement->fetchColumn();
    }

    public function intakeCount(int $hour, string $key): int
    {
        $statement = $this->pdo->prepare('SELECT n FROM ' . $this->intakeTable . ' WHERE hr = ? AND k = ?');
        $statement->execute([$hour, $key]);
        return (int) $statement->fetchColumn();
    }

    /**
     * Ставит служебную отметку, если её ещё нет, одним запросом.
     * true — отметку поставил именно этот вызов: из одновременных отправок «раз в сутки» сработает только одна.
     */
    public function addIntakeOnce(int $hour, string $key): bool
    {
        $statement = $this->pdo->prepare(($this->mysql ? 'INSERT IGNORE INTO ' : 'INSERT OR IGNORE INTO ')
            . $this->intakeTable . ' (hr, k, n) VALUES (?, ?, 1)');
        $statement->execute([$hour, Text::cut($key, 191)]);
        return $statement->rowCount() === 1;
    }

    public function hits(int $from, int $to, bool $withTest): array
    {
        $sql = 'SELECT ' . implode(', ', self::COLUMNS) . ', n FROM ' . $this->hitsTable
            . ' WHERE hr >= ? AND hr < ?' . ($withTest ? '' : ' AND test = 0')
            . ' ORDER BY hr, ev, page, ch';
        $statement = $this->pdo->prepare($sql);
        $statement->execute([$from, $to]);
        $out = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $row['hr'] = (int) $row['hr'];
            $row['test'] = (int) $row['test'];
            $row['n'] = (int) $row['n'];
            $out[] = $row;
        }
        return $out;
    }

    public function sum(int $from, int $to, bool $withTest, array $groupBy): array
    {
        $columns = Row::groupColumns($groupBy);
        $select = $columns === [] ? '' : implode(', ', $columns) . ', ';
        $sql = 'SELECT ' . $select . 'SUM(n) AS n FROM ' . $this->hitsTable
            . ' WHERE hr >= ? AND hr < ?' . ($withTest ? '' : ' AND test = 0')
            . ($columns === [] ? '' : ' GROUP BY ' . implode(', ', $columns) . ' ORDER BY ' . implode(', ', $columns));
        $statement = $this->pdo->prepare($sql);
        $statement->execute([$from, $to]);
        $out = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if ($row['n'] === null) {
                continue;
            }
            foreach ($row as $column => $value) {
                $row[$column] = in_array($column, ['hr', 'test', 'n'], true) ? (int) $value : (string) $value;
            }
            $out[] = $row;
        }
        return $out;
    }

    public function intake(int $from, int $to): array
    {
        $statement = $this->pdo->prepare('SELECT hr, k, n FROM ' . $this->intakeTable . ' WHERE hr >= ? AND hr < ? ORDER BY hr, k');
        $statement->execute([$from, $to]);
        $out = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $out[] = ['hr' => (int) $row['hr'], 'k' => (string) $row['k'], 'n' => (int) $row['n']];
        }
        return $out;
    }

    public function purge(int $before): int
    {
        $removed = 0;
        foreach ([$this->hitsTable, $this->intakeTable] as $table) {
            $statement = $this->pdo->prepare("DELETE FROM $table WHERE hr < ?");
            $statement->execute([$before]);
            $removed += $statement->rowCount();
        }
        return $removed;
    }

    public function deleteTest(): int
    {
        return (int) $this->pdo->exec('DELETE FROM ' . $this->hitsTable . ' WHERE test = 1')
            + (int) $this->pdo->exec('DELETE FROM ' . $this->intakeTable . " WHERE k LIKE 'test:%'");
    }

    private function transaction(callable $work): void
    {
        $this->pdo->beginTransaction();
        try {
            $work();
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }
}
