<?php
/**
 * Общая часть отдельного приёмника: настройки, хранилище, приём, скрипт, выгрузка и страница отчёта.
 *
 * Очистка старых данных идёт без cron: первая отправка за сутки удаляет данные старше срока хранения
 * и оставляет в учёте приёма служебную отметку cleanup.
 */
declare(strict_types=1);

namespace Tikho\Standalone;

use Tikho\Channel;
use Tikho\Config;
use Tikho\PdoStore;
use Tikho\Receiver;
use Tikho\Report;

require_once __DIR__ . '/core/autoload.php';

final class App
{
    private const PLACEHOLDER = 'ЗАМЕНИТЕ';
    private const MIN_KEY = 24;

    private const SITE_DEFAULTS = [
        'database' => ['type' => 'sqlite', 'file' => __DIR__ . '/data/tikho.sqlite'],
        'ignore' => '',
        'forms' => '',
        'thanks' => '',
        'spa' => true,
        'public_url' => '',
    ];

    /** @return array<string, mixed> */
    public static function settings(): array
    {
        $file = __DIR__ . '/config.php';
        if (!is_file($file)) {
            throw new SetupError('Нет файла config.php: скопируйте config.sample.php в config.php и поменяйте значения.');
        }
        $values = require $file;
        if (!is_array($values)) {
            throw new SetupError('config.php должен возвращать массив настроек, как в config.sample.php.');
        }
        $values += self::SITE_DEFAULTS;
        // Ключи-заглушки из образца известны всем, а короткие легко подобрать — с ними приём по ключу и выгрузка не работают.
        foreach (['test_key', 'export_key'] as $key) {
            if (!is_string($values[$key] ?? null) || strpos($values[$key], self::PLACEHOLDER) !== false
                || strlen(trim($values[$key])) < self::MIN_KEY) {
                $values[$key] = '';
            }
        }
        return $values;
    }

    /** @param array<string, mixed> $settings */
    public static function config(array $settings): Config
    {
        return new Config($settings);
    }

    /** @param array<string, mixed> $settings */
    public static function store(array $settings): PdoStore
    {
        $db = is_array($settings['database']) ? $settings['database'] : [];
        $prefix = is_string($db['prefix'] ?? null) ? $db['prefix'] : 'tikho_';
        if (($db['type'] ?? 'sqlite') === 'mysql') {
            $pdo = new \PDO((string) ($db['dsn'] ?? ''), (string) ($db['user'] ?? ''), (string) ($db['password'] ?? ''), [\PDO::ATTR_TIMEOUT => 5]);
            return new PdoStore($pdo, $prefix);
        }
        $file = (string) ($db['file'] ?? self::SITE_DEFAULTS['database']['file']);
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new SetupError('Не удалось создать папку для базы: ' . $dir . '. Создайте её и дайте PHP права на запись.');
        }
        $store = PdoStore::sqlite($file, $prefix);
        // CREATE TABLE IF NOT EXISTS в SQLite почти ничего не стоит, а первые отправки
        // на новой базе не теряются, даже если пришли одновременно.
        $store->install();
        return $store;
    }

    public static function receive(): void
    {
        try {
            $settings = self::settings();
            $store = self::store($settings);
        } catch (\Throwable $e) {
            http_response_code(500);
            return;
        }
        $receiver = new Receiver(self::config($settings), $store);
        $now = time();
        $status = $receiver->handle(
            (string) file_get_contents('php://input'),
            (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''),
            (string) ($_SERVER['HTTP_ORIGIN'] ?? ''),
            $now
        );
        if ($status === 500) {
            try {
                $store->install(); // таблиц нет — создаём для следующих отправок
            } catch (\Throwable $e) {
            }
        }
        http_response_code($status);
        header('Cache-Control: no-store');
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        self::dailyCleanup($receiver, $store, $now);
    }

    public static function script(): void
    {
        header('Content-Type: application/javascript; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        // Смена режима доходит до посетителей за 5 минут.
        header('Cache-Control: public, max-age=300');
        try {
            $settings = self::settings();
        } catch (\Throwable $e) {
            echo "/* tikho: приёмник не настроен — откройте report.php */\n";
            return;
        }
        $mode = self::config($settings)->mode();
        if ($mode === Config::MODE_OFF) {
            echo "/* tikho: выключен */\n";
            return;
        }
        $config = array_filter([
            // Без public_url — относительный адрес: скрипт найдёт receive.php рядом с собой (а не по заголовку Host).
            'endpoint' => trim((string) $settings['public_url']) !== '' ? self::publicUrl($settings, 'receive.php') : 'receive.php',
            'ignore' => (string) $settings['ignore'],
            'forms' => (string) $settings['forms'],
            'thanks' => (string) $settings['thanks'],
            'spa' => $settings['spa'] ? '' : '0',
        ], 'strlen');
        $json = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        echo 'window.tikhoConfig=' . json_encode($config, $json) . ';'
            . 'window.tikho=window.tikho||function(){(tikho.q=tikho.q||[]).push(arguments)};' . "\n";
        $core = (string) file_get_contents(__DIR__ . '/tikho.js');
        if ($mode === Config::MODE_ON) {
            echo $core;
            return;
        }
        // Режим проверки: скрипт работает только у того, кто открыл сайт по проверочной ссылке.
        echo 'if((function(){var m=/[?&]tikho_test=([^&#]*)/.exec(location.search),k="";'
            . 'try{if(m&&(!m[1]||m[1]==="off"))sessionStorage.removeItem("tikho_test");k=sessionStorage.getItem("tikho_test")||""}catch(e){}'
            . 'return m?!!(m[1]&&m[1]!=="off"):!!k})()){' . "\n" . $core . "\n}\n";
    }

    public static function export(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        try {
            $settings = self::settings();
            $config = self::config($settings);
            if (!$config->isExportKey(self::requestKey())) {
                self::json(403, ['error' => 'Нужен ключ выгрузки']);
                return;
            }
            [$status, $data] = (new Report($config, self::store($settings)))->request(
                (string) ($_GET['from'] ?? ''),
                (string) ($_GET['to'] ?? ''),
                (string) ($_GET['format'] ?? ''),
                (string) ($_GET['test'] ?? '') === '1',
                time()
            );
            $hosts = $config->allowedHosts();
            self::json($status, $status === 200 ? ['site' => $hosts[0] ?? '', 'mode' => $config->mode()] + $data : $data);
        } catch (\Throwable $e) {
            self::json(500, ['error' => $e instanceof SetupError ? $e->getMessage() : 'Ошибка приёмника, откройте report.php']);
        }
    }

    public static function report(): void
    {
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex');
        $page = new Page();
        try {
            $settings = self::settings();
        } catch (SetupError $e) {
            $page->setup($e->getMessage(), self::checks(null, false));
            return;
        }
        $config = self::config($settings);
        if ($config->exportKey() === '' || $config->testKey() === '') {
            $page->setup('Задайте в config.php два разных ключа — test_key и export_key, не короче 24 символов. Готовые случайные: '
                . Config::newKey() . ' и ' . Config::newKey() . '.', self::checks($settings, false));
            return;
        }
        $key = self::requestKey();
        if (!$config->isExportKey($key)) {
            $page->login($key !== ''); // ключ из 32 случайных символов перебором не подобрать — задержка не нужна
            return;
        }
        try {
            $store = self::store($settings);
            $store->install();
            if (($_POST['do'] ?? '') === 'purge_test') {
                $store->deleteTest();
                $page->notice('Проверочные данные удалены.');
            }
            $report = new Report($config, $store);
            $data = $report->dashboard(14, time());
            $timezone = new \DateTimeZone($config->timezone());
            $from = (new \DateTimeImmutable('today', $timezone))->modify('-13 days')->getTimestamp();
            $testLines = Report::testLines($report->testSummary($from, time() + 3600));
        } catch (\Throwable $e) {
            $page->setup('Не удалось открыть базу: ' . $e->getMessage(), self::checks($settings));
            return;
        }
        $page->dashboard($config, $data, self::publicUrl($settings, 'load.php'), $key, self::checks($settings), $testLines);
    }

    /** Адрес файла приёмника без протокола: //домен/папка/файл. */
    public static function publicUrl(array $settings, string $file): string
    {
        $base = is_string($settings['public_url'] ?? null) ? trim($settings['public_url']) : '';
        if ($base !== '') {
            return rtrim($base, '/') . '/' . $file;
        }
        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        if (!preg_match('/^[a-z0-9.-]+(:\d+)?$/i', $host)) {
            $host = '';
        }
        $dir = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
        return '//' . strtolower($host) . $dir . '/' . $file;
    }

    /**
     * Проверки установки для страницы отчёта.
     *
     * @param array<string, mixed>|null $settings
     * @return list<array{0: bool, 1: string}> [в порядке ли, текст]
     */
    public static function checks(?array $settings, bool $detailed = true): array
    {
        $checks = [
            [PHP_VERSION_ID >= 70400, 'PHP ' . PHP_VERSION . (PHP_VERSION_ID >= 70400 ? '' : ' — нужен 7.4 или новее')],
            [extension_loaded('pdo_sqlite') || extension_loaded('pdo_mysql'), 'Драйверы базы: ' . (implode(', ', array_filter(['pdo_sqlite', 'pdo_mysql'], 'extension_loaded')) ?: 'нет ни pdo_sqlite, ни pdo_mysql')],
            [is_file(__DIR__ . '/tikho.js'), 'Скрипт tikho.js на месте'],
        ];
        if ($settings !== null) {
            $db = is_array($settings['database']) ? $settings['database'] : [];
            if (($db['type'] ?? 'sqlite') === 'sqlite') {
                $file = (string) ($db['file'] ?? '');
                $dir = dirname($file);
                $checks[] = [is_dir($dir) && is_writable($dir), 'Папка базы доступна на запись' . ($detailed ? ': ' . $dir : '')];
                $inside = strpos(realpath($dir) ?: $dir, __DIR__) === 0;
                if ($inside && stripos((string) ($_SERVER['SERVER_SOFTWARE'] ?? ''), 'apache') === false) {
                    $checks[] = [false, 'База лежит в папке приёмника, а сервер не Apache: закройте папку data от скачивания (см. README) или перенесите базу вне папки сайта'];
                }
            }
            $hosts = (array) ($settings['allowed_hosts'] ?? []);
            if ($hosts === []) {
                $checks[] = [false, 'Свои домены не заданы — отправки принимаются с любых сайтов'];
            } elseif (in_array('example.ru', $hosts, true)) {
                $checks[] = [false, 'В allowed_hosts остался образец example.ru — укажите домен сайта'];
            } else {
                $checks[] = [true, 'Свои домены: ' . implode(', ', $hosts)];
            }
        }
        return $checks;
    }

    private static function dailyCleanup(Receiver $receiver, PdoStore $store, int $now): void
    {
        $day = intdiv($now, 86400) * 86400;
        try {
            // Проверка и отметка — один запрос: две одновременные отправки не запустят очистку дважды.
            if (!$store->addIntakeOnce($day, 'cleanup')) {
                return;
            }
            $receiver->cleanup($now);
        } catch (\Throwable $e) {
            // Очистка не должна мешать приёму.
        }
    }

    private static function requestKey(): string
    {
        foreach ([$_SERVER['HTTP_X_TIKHO_KEY'] ?? null, $_POST['key'] ?? null, $_GET['key'] ?? null] as $value) {
            if (is_string($value) && $value !== '') {
                return substr(trim($value), 0, 64);
            }
        }
        return '';
    }

    /** @param array<string, mixed> $data */
    private static function json(int $status, array $data): void
    {
        http_response_code($status);
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
    }
}

final class SetupError extends \RuntimeException
{
}

/** HTML страницы отчёта. Всё, что выводится, экранируется. */
final class Page
{
    private string $notice = '';

    public function notice(string $text): void
    {
        $this->notice = $text;
    }

    /** @param list<array{0: bool, 1: string}> $checks */
    public function setup(string $message, array $checks): void
    {
        $this->start('Настройка');
        echo '<div class="warn">' . self::e($message) . '</div>';
        $this->checks($checks);
        echo '<p>Подробная инструкция — в файле README.md рядом с приёмником.</p>';
        $this->end();
    }

    public function login(bool $failed): void
    {
        $this->start('Вход');
        if ($failed) {
            echo '<div class="warn">Ключ не подошёл.</div>';
        }
        echo '<form method="post"><label>Ключ выгрузки (export_key из config.php)<br>'
            . '<input type="password" name="key" autocomplete="current-password" autofocus required></label> '
            . '<button type="submit">Открыть</button></form>';
        $this->end();
    }

    /**
     * @param array<string, mixed> $data результат Report::dashboard
     * @param list<array{0: bool, 1: string}> $checks
     */
    public function dashboard(Config $config, array $data, string $script, string $key, array $checks, array $testLines = []): void
    {
        $modes = [Config::MODE_OFF => 'выключен', Config::MODE_TEST => 'проверка по ссылке', Config::MODE_ON => 'включён для всех посетителей'];
        $this->start('Отчёт');
        if ($this->notice !== '') {
            echo '<div class="ok">' . self::e($this->notice) . '</div>';
        }
        echo '<p>Режим: <b>' . self::e($modes[$config->mode()] ?? $config->mode()) . '</b>. Меняется в config.php, на сайте — в течение 5 минут. '
            . 'Время — по часовому поясу ' . self::e($data['timezone']) . '.</p>';

        echo '<h2>Код для сайта</h2><p>Вставьте перед <code>&lt;/head&gt;</code> на всех страницах (в Tilda — «Настройки сайта → Ещё → HTML-код для вставки внутрь head»):</p>';
        echo '<pre>' . self::e("<script>window.tikho=window.tikho||function(){(tikho.q=tikho.q||[]).push(arguments)}</script>\n"
            . '<script src="' . $script . '" defer></script>') . '</pre>';
        echo '<p>Первая строка нужна, если код сайта вызывает <code>tikho(\'…\')</code> раньше, чем загрузится счётчик. Без неё такие вызовы дают ошибку.</p>';
        $hosts = $config->allowedHosts();
        if ($hosts !== []) {
            echo '<p>Проверочная ссылка: <code>' . self::e('https://' . $hosts[0] . '/?tikho_test=' . $config->testKey()) . '</code> — счётчик заработает в этой вкладке до её закрытия, записи будут помечены как проверочные. '
                . 'Если сайт открывается по другому адресу (http, порт, зеркало) — подставьте его.</p>';
        }
        echo '<p>Подойдёт любой адрес сайта с <code>?tikho_test=' . self::e($config->testKey()) . '</code>, в том числе вместе с метками: <code>?tikho_test=…&amp;utm_source=test&amp;utm_medium=cpc</code>.</p>';
        if ($testLines !== []) {
            echo '<h2>Что набрала проверка</h2><p>За 14 дней. В цифрах ниже проверочных данных нет.</p>';
            $this->table(['Проверка', 'Сколько'], $testLines);
            echo '<form method="post" onsubmit="return confirm(\'Удалить проверочные данные? Рабочие цифры не изменятся.\')"><input type="hidden" name="key" value="' . self::e($key) . '">'
                . '<input type="hidden" name="do" value="purge_test"><button type="submit">Удалить проверочные данные</button></form>';
        }

        $date = static function (string $day): string {
            return substr($day, 8, 2) . '.' . substr($day, 5, 2) . '.' . substr($day, 0, 4);
        };
        echo '<h2>Последние 14 дней</h2>';
        $rows = [];
        foreach ($data['days'] as $day => $v) {
            $rows[] = array_merge([$date($day)], array_values($v));
        }
        $this->table(['Дата', 'Визиты', 'Просмотры', 'Заявки', 'Звонки', 'Мессенджеры', 'Почта', 'Скачивания', 'Свои события'], $rows);

        echo '<h2>Каналы за 14 дней</h2><p>Обращения — заявки, звонки, мессенджеры и почта, в том числе на страницах после входа.</p>';
        $rows = [];
        foreach ($data['channels'] as $ch => $v) {
            $rows[] = [Channel::LABELS[$ch] ?? $ch, $v['visits'], $v['leads']];
        }
        $this->table(['Канал', 'Визиты', 'Обращения'], $rows);

        echo '<h2>Приём отправок</h2><p>Сколько отправок дошло, сколько записано и сколько отсеяно. Если визиты «пропали», здесь видно, доходят ли посетители до счётчика.</p>';
        $rows = [];
        foreach ($data['intake'] as $day => $v) {
            if ($v['in'] > 0) {
                $rows[] = [$date($day), $v['in'], $v['ok'], $v['bot'], $v['wd'], $v['other'], $v['via_f'], $v['limit']];
            }
        }
        $this->table(['Дата', 'Дошло', 'Записано', 'Роботы', 'Автоматические браузеры', 'Прочие отказы', 'Запасным способом', 'Сведено в «другое»'], $rows);

        echo '<h2>Выгрузка</h2><p>JSON для дашборда и таблиц: <code>export.php?from=ГГГГ-ММ-ДД&amp;to=ГГГГ-ММ-ДД</code>, ключ — в заголовке <code>X-Tikho-Key</code>. '
            . '<code>format=summary</code> — короткая сводка, <code>test=1</code> — с проверочными.</p>';
        echo '<h2>Проверка установки</h2>';
        $this->checks($checks);
        $this->end();
    }

    /** @param list<array{0: bool, 1: string}> $checks */
    private function checks(array $checks): void
    {
        echo '<ul class="checks">';
        foreach ($checks as [$fine, $text]) {
            echo '<li class="' . ($fine ? 'yes' : 'no') . '">' . ($fine ? '✓ ' : '✗ ') . self::e($text) . '</li>';
        }
        echo '</ul>';
    }

    /**
     * @param list<string> $head
     * @param list<list<int|string>> $rows
     */
    private function table(array $head, array $rows): void
    {
        if ($rows === []) {
            echo '<p><i>Пока пусто.</i></p>';
            return;
        }
        echo '<div class="scroll"><table><thead><tr>';
        foreach ($head as $cell) {
            echo '<th>' . self::e($cell) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($rows as $row) {
            echo '<tr>';
            foreach ($row as $cell) {
                echo '<td>' . self::e((string) $cell) . '</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table></div>';
    }

    private function start(string $title): void
    {
        echo '<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex"><title>' . self::e($title) . ' — tikho</title><style>'
            . ':root{--bg:#fff;--fg:#1d1d1f;--muted:#6e6e73;--line:#e5e5ea;--accent:#ff5a1f;--ok:#1a7f37;--bad:#c62828}'
            . '@media (prefers-color-scheme:dark){:root{--bg:#161618;--fg:#f2f2f7;--muted:#a1a1a6;--line:#2c2c2e;--ok:#4ac26b;--bad:#ff6b6b}}'
            . 'body{margin:0;background:var(--bg);color:var(--fg);font:15px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}'
            . 'main{max-width:1000px;margin:0 auto;padding:24px 16px}h1{margin:0 0 16px;font-size:24px}h1 b{color:var(--accent)}'
            . 'h2{margin:28px 0 8px;font-size:18px}p{color:var(--muted)}code,pre{font:13px/1.5 ui-monospace,Menlo,Consolas,monospace}'
            . 'pre{background:var(--line);padding:10px 12px;border-radius:8px;white-space:pre-wrap;word-break:break-all;color:var(--fg)}'
            . '.scroll{overflow-x:auto}table{border-collapse:collapse;width:100%;font-variant-numeric:tabular-nums}'
            . 'th,td{padding:6px 10px;border-bottom:1px solid var(--line);text-align:right;white-space:nowrap}th:first-child,td:first-child{text-align:left}'
            . 'th{color:var(--muted);font-weight:600;white-space:normal;vertical-align:bottom}.warn,.ok{padding:10px 12px;border-radius:8px;margin:12px 0}'
            . '.warn{border:1px solid var(--bad)}.ok{border:1px solid var(--ok)}.checks{list-style:none;padding:0}.yes{color:var(--ok)}.no{color:var(--bad)}'
            . 'input,button{font:inherit;padding:6px 10px;border-radius:6px;border:1px solid var(--line);background:var(--bg);color:var(--fg)}'
            . 'button{border-color:var(--accent);cursor:pointer}</style></head><body><main><h1><b>tikho</b> · ' . self::e($title) . '</h1>';
    }

    private function end(): void
    {
        echo '</main></body></html>';
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
