<?php
declare(strict_types=1);

namespace Tikho\WordPress;

use Tikho\Config;
use Tikho\Receiver;
use Tikho\Report;

defined('ABSPATH') || exit;

/**
 * Подключение к WordPress: вывод скрипта, приём через REST API, выгрузка, ежедневная очистка.
 */
final class Plugin
{
    public const CRON_HOOK = 'tikho_cleanup';

    public static function boot(): void
    {
        add_action('wp_head', [self::class, 'printScript'], 1);
        add_action('rest_api_init', [self::class, 'routes']);
        add_action(self::CRON_HOOK, [self::class, 'cleanup']);
        if (is_admin()) {
            Admin::boot();
        }
    }

    public static function activate(): void
    {
        self::install();
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK);
        }
    }

    public static function deactivate(): void
    {
        wp_clear_scheduled_hook(self::CRON_HOOK);
    }

    /** Таблицы и настройки. Безопасно вызывать повторно — при обновлении плагина. */
    public static function install(): void
    {
        self::store()->install();
        Settings::ensure();
        update_option(Settings::DB_OPTION, Settings::DB_VERSION, false);
    }

    /** Вызывается из админки: если плагин обновили, таблицы и расписание приводятся в порядок. */
    public static function maybeUpgrade(): void
    {
        if (get_option(Settings::DB_OPTION) !== Settings::DB_VERSION) {
            self::install();
        }
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK);
        }
    }

    public static function store(): WpdbStore
    {
        global $wpdb;
        return new WpdbStore($wpdb);
    }

    /** Адрес приёмника без домена: так он работает и на зеркалах сайта, и при смене http/https. */
    public static function endpoint(array $settings): string
    {
        $url = $settings['receiver'] === 'rest' ? rest_url('tikho/v1/e') : plugins_url('receive.php', TIKHO_FILE);
        return wp_make_link_relative($url);
    }

    /**
     * Скрипт на страницах сайта.
     *  — «Выключен»: ничего не выводится.
     *  — «Включён»: скрипт у всех посетителей, кроме сотрудников сайта (если так настроено).
     *  — «Проверка» и сотрудники: маленький загрузчик, который подключает скрипт только по проверочной ссылке.
     *    Обычные посетители не отправляют ничего.
     */
    public static function printScript(): void
    {
        $settings = Settings::all();
        if ($settings['mode'] === Config::MODE_OFF || is_admin() || is_feed() || is_preview() || is_customize_preview()) {
            return;
        }
        $staff = $settings['exclude_staff'] && current_user_can('edit_posts');
        $full = $settings['mode'] === Config::MODE_ON && !$staff;

        $config = array_filter([
            'endpoint' => self::endpoint($settings),
            'ignore' => $settings['ignore'],
            'forms' => $settings['forms'],
            'thanks' => $settings['thanks'],
            'spa' => $settings['spa'] ? '' : '0',
        ], 'strlen');
        $src = plugins_url('assets/tikho.js', TIKHO_FILE) . '?ver=' . rawurlencode(TIKHO_VERSION);
        $json = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE;

        $js = 'window.tikhoConfig=' . wp_json_encode($config, $json) . ';'
            . 'window.tikho=window.tikho||function(){(tikho.q=tikho.q||[]).push(arguments)};';

        if ($full) {
            wp_print_inline_script_tag($js, ['id' => 'tikho-config']);
            wp_print_script_tag(['src' => $src, 'defer' => true, 'id' => 'tikho-js']);
            return;
        }
        $js .= '(function(){var m=/[?&]tikho_test=([^&#]*)/.exec(location.search),k="";'
            . 'try{if(m&&(!m[1]||m[1]==="off"))sessionStorage.removeItem("tikho_test");k=sessionStorage.getItem("tikho_test")||""}catch(e){}'
            . 'if(m?(m[1]&&m[1]!=="off"):k){var s=document.createElement("script");s.src=' . wp_json_encode($src, $json) . ';'
            . 's.id="tikho-js";document.head.appendChild(s)}})();';
        wp_print_inline_script_tag($js, ['id' => 'tikho-loader']);
    }

    public static function routes(): void
    {
        register_rest_route('tikho/v1', '/e', [
            'methods' => 'POST',
            'callback' => [self::class, 'receive'],
            'permission_callback' => '__return_true', // приём открыт всем: это отправки со страниц сайта
        ]);
        register_rest_route('tikho/v1', '/export', [
            'methods' => 'GET',
            'callback' => [self::class, 'export'],
            'permission_callback' => '__return_true', // доступ проверяется ключом выгрузки внутри
        ]);
    }

    /** Приём через REST API — запасной путь, если быстрый приёмник заблокирован. */
    public static function receive(\WP_REST_Request $request): \WP_REST_Response
    {
        $status = (new Receiver(Settings::config(), self::store()))->handle(
            (string) $request->get_body(),
            isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- строка только разбирается и не сохраняется
            (string) $request->get_header('origin'),
            time()
        );
        $response = new \WP_REST_Response(null, $status);
        $response->header('Cache-Control', 'no-store');
        return $response;
    }

    /**
     * Выгрузка для дашборда и проверок: /wp-json/tikho/v1/export?from=2026-11-01&to=2026-11-30
     * Ключ — в заголовке X-Tikho-Key или параметре key. format=summary — короткая сводка. test=1 — с проверочными.
     */
    public static function export(\WP_REST_Request $request): \WP_REST_Response
    {
        $settings = Settings::all();
        $config = Settings::config($settings);
        $key = (string) ($request->get_header('x_tikho_key') ?: $request->get_param('key'));
        if (!$config->isExportKey($key)) {
            return self::noStore(new \WP_REST_Response(['error' => 'Нужен ключ выгрузки'], 403));
        }

        $timezone = new \DateTimeZone($config->timezone());
        $today = new \DateTimeImmutable('today', $timezone);
        $from = self::date((string) $request->get_param('from'), $timezone) ?? $today->modify('-30 days');
        $to = self::date((string) $request->get_param('to'), $timezone) ?? $today;
        if ($to < $from) {
            return self::noStore(new \WP_REST_Response(['error' => 'Дата «to» раньше «from»'], 400));
        }
        if ($from->diff($to)->days > 400) {
            return self::noStore(new \WP_REST_Response(['error' => 'Не больше 400 дней за раз'], 400));
        }

        $report = new Report($config, self::store());
        $withTest = (string) $request->get_param('test') === '1';
        $start = $from->getTimestamp();
        $end = $to->modify('+1 day')->getTimestamp();
        $data = (string) $request->get_param('format') === 'summary'
            ? $report->summary($start, $end, $withTest)
            : $report->export($start, $end, $withTest);

        return self::noStore(new \WP_REST_Response([
            'site' => (string) wp_parse_url(home_url(), PHP_URL_HOST),
            'mode' => $settings['mode'],
            'period' => [$from->format('Y-m-d'), $to->format('Y-m-d')],
            'test' => $withTest,
        ] + $data, 200));
    }

    public static function cleanup(): void
    {
        (new Receiver(Settings::config(), self::store()))->cleanup(time());
    }

    private static function date(string $value, \DateTimeZone $timezone): ?\DateTimeImmutable
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, $timezone);
        return $date ?: null;
    }

    private static function noStore(\WP_REST_Response $response): \WP_REST_Response
    {
        $response->header('Cache-Control', 'no-store');
        return $response;
    }
}
