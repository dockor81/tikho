<?php
declare(strict_types=1);

namespace Tikho\WordPress;

use Tikho\Channel;
use Tikho\Config;
use Tikho\Report;

defined('ABSPATH') || exit;

/**
 * Страница «tikho» в админке: режим, проверка, цифры за 14 дней, учёт приёма, настройки, выгрузка.
 */
final class Admin
{
    private const PAGE = 'tikho';
    private const ACTION = 'tikho_save';

    private const MODES = [
        Config::MODE_OFF => ['Выключен', 'скрипт не выводится, отправки не принимаются, накопленные данные сохраняются'],
        Config::MODE_TEST => ['Проверка по ссылке', 'скрипт работает только у того, кто открыл сайт по проверочной ссылке; такие данные помечаются как проверочные и в отчёты не попадают'],
        Config::MODE_ON => ['Включён для всех посетителей', 'обычный режим работы'],
    ];

    public static function boot(): void
    {
        add_action('admin_menu', [self::class, 'menu']);
        add_action('admin_init', [Plugin::class, 'maybeUpgrade']);
        add_action('admin_init', [self::class, 'privacyText']);
        add_action('admin_post_' . self::ACTION, [self::class, 'save']);
        add_filter('plugin_action_links_' . plugin_basename(TIKHO_FILE), [self::class, 'links']);
    }

    public static function menu(): void
    {
        add_menu_page('tikho — обезличенный счётчик', 'tikho', 'manage_options', self::PAGE, [self::class, 'render'], 'dashicons-chart-area', 81);
    }

    /** @param array<string, string> $links */
    public static function links(array $links): array
    {
        array_unshift($links, '<a href="' . esc_url(admin_url('admin.php?page=' . self::PAGE)) . '">Настройки</a>');
        return $links;
    }

    /** Шаблон абзаца для политики конфиденциальности — в «Настройки → Конфиденциальность → Руководство». */
    public static function privacyText(): void
    {
        if (!function_exists('wp_add_privacy_policy_content')) {
            return;
        }
        $days = (int) Settings::all()['retention_days'];
        $text = '<p class="privacy-policy-tutorial"><strong>Это шаблон. Согласуйте текст со своим юристом.</strong></p>'
            . '<p>На сайте работает счётчик посещаемости tikho. Он ведёт обезличенный учёт без cookie и идентификаторов: '
            . 'не сохраняет IP-адрес, строку браузера и содержимое форм. Сохраняются только обобщённые сведения с точностью до часа: '
            . 'адрес страницы без параметров, источник перехода (домен сайта и UTM-метки), тип устройства, операционная система и браузер '
            . 'одним словом, событие — просмотр, прокрутка, время на странице, звонок, заявка, переход в мессенджер или на почту, скачивание файла, другие действия, которые отмечает сайт.</p>'
            . '<p>Чтобы обращения на следующих страницах относились к тому же источнику, браузер хранит источник перехода в памяти вкладки '
            . 'до её закрытия. Сведения хранятся ' . $days . ' дней и используются только для статистики посещаемости сайта.</p>';
        wp_add_privacy_policy_content('tikho', wp_kses_post($text));
    }

    public static function save(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('Недостаточно прав', '', ['response' => 403]);
        }
        check_admin_referer(self::ACTION);
        $do = isset($_POST['do']) ? sanitize_key(wp_unslash($_POST['do'])) : '';
        $post = wp_unslash($_POST);
        $done = 'saved';

        if ($do === 'mode') {
            Settings::save(['mode' => sanitize_key($post['mode'] ?? '')]);
        } elseif ($do === 'settings') {
            $forms = sanitize_key($post['forms_mode'] ?? 'all');
            Settings::save([
                'timezone' => sanitize_text_field($post['timezone'] ?? ''),
                'retention_days' => absint($post['retention_days'] ?? 0),
                'max_new_rows' => absint($post['max_new_rows'] ?? 0),
                'exclude_staff' => !empty($post['exclude_staff']),
                'forms' => $forms === 'none' ? 'none' : ($forms === 'selector' ? sanitize_text_field($post['forms_selector'] ?? '') : ''),
                'ignore' => sanitize_text_field($post['ignore'] ?? ''),
                'thanks' => sanitize_text_field($post['thanks'] ?? ''),
                'spa' => !empty($post['spa']),
                'custom_events' => !empty($post['custom_events']),
                'receiver' => sanitize_key($post['receiver'] ?? 'fast'),
                'bots' => sanitize_textarea_field($post['bots'] ?? ''),
                'allowed_hosts' => sanitize_textarea_field($post['allowed_hosts'] ?? ''),
            ]);
        } elseif ($do === 'bots_default') {
            Settings::save(['bots' => Config::DEFAULT_BOTS]);
        } elseif ($do === 'keys') {
            Settings::save(['test_key' => Config::newKey(), 'export_key' => Config::newKey()]);
            $done = 'keys';
        } elseif ($do === 'purge_test') {
            Plugin::store()->deleteTest();
            $done = 'purged';
        }
        wp_safe_redirect(admin_url('admin.php?page=' . self::PAGE . '&done=' . $done));
        exit;
    }

    public static function render(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $s = Settings::all();
        $config = Settings::config($s);
        $notices = ['saved' => 'Сохранено.', 'keys' => 'Ключи заменены. Старая проверочная ссылка и ключ выгрузки больше не работают.', 'purged' => 'Проверочные данные удалены.'];
        $done = isset($_GET['done']) ? sanitize_key(wp_unslash($_GET['done'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification

        echo '<div class="wrap"><h1>tikho — обезличенный счётчик</h1>';
        if (isset($notices[$done])) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($notices[$done]) . '</p></div>';
        }
        echo '<p style="max-width:760px">Считает визиты, просмотры и обращения без cookie и идентификаторов и не зависит от баннера согласия. '
            . 'Не сохраняет IP-адрес, строку браузера и содержимое форм; время — с точностью до часа.</p>';

        self::renderMode($s);
        self::renderTest($s);
        self::renderNumbers($config);
        self::renderSettings($s);
        self::renderExport($s);
        echo '</div>';
    }

    /** @param array<string, mixed> $s */
    private static function renderMode(array $s): void
    {
        echo '<h2>Режим</h2>';
        self::formStart('mode');
        echo '<fieldset>';
        foreach (self::MODES as $mode => [$label, $hint]) {
            echo '<label style="display:block;margin:6px 0"><input type="radio" name="mode" value="' . esc_attr($mode) . '"'
                . checked($s['mode'], $mode, false) . '> <b>' . esc_html($label) . '</b> — ' . esc_html($hint) . '</label>';
        }
        echo '</fieldset>';
        submit_button('Сохранить режим');
        echo '</form>';
    }

    /** @param array<string, mixed> $s */
    private static function renderTest(array $s): void
    {
        $link = home_url('/?tikho_test=' . rawurlencode((string) $s['test_key']));
        echo '<h2>Проверка</h2><p>Откройте сайт по этой ссылке: счётчик заработает в этой вкладке до её закрытия, а записи будут помечены как проверочные. '
            . 'Работает в режимах «Проверка по ссылке» и «Включён». Выключить на этой вкладке — <code>?tikho_test=off</code>.</p>';
        echo '<p><input type="text" readonly class="large-text code" value="' . esc_attr($link) . '" onclick="this.select()"></p>';
        try {
            $config = Settings::config($s);
            $from = (new \DateTimeImmutable('today', new \DateTimeZone($config->timezone())))->modify('-13 days')->getTimestamp();
            $lines = Report::testLines((new Report($config, Plugin::store()))->testSummary($from, time() + HOUR_IN_SECONDS));
        } catch (\Throwable $e) {
            $lines = [];
        }
        if ($lines === []) {
            echo '<p><i>Проверочных данных за 14 дней нет.</i></p>';
        } else {
            echo '<p>Что набрала проверка за 14 дней (в цифрах ниже её нет):</p>';
            self::table(['Проверка', 'Сколько'], $lines);
            echo '<p></p>';
            self::formStart('purge_test', 'display:inline-block;margin-right:8px', 'Удалить проверочные данные? Рабочие цифры не изменятся.');
            submit_button('Удалить проверочные данные', 'secondary', 'submit', false);
            echo '</form>';
        }
    }

    private static function renderNumbers(Config $config): void
    {
        try {
            $data = (new Report($config, Plugin::store()))->dashboard(14, time());
        } catch (\Throwable $e) {
            echo '<div class="notice notice-error"><p>Не удалось прочитать данные: ' . esc_html($e->getMessage()) . '</p></div>';
            return;
        }
        $date = static function (string $day): string {
            return wp_date('d.m.Y', strtotime($day . ' 12:00:00'));
        };

        echo '<h2>Последние 14 дней</h2>';
        echo '<p>Визит — заход на сайт: первая страница, источник которой определён. Время — по часовому поясу ' . esc_html($data['timezone']) . '.</p>';
        $rows = [];
        foreach ($data['days'] as $day => $v) {
            $rows[] = array_merge([$date($day)], array_values($v));
        }
        self::table(['Дата', 'Визиты', 'Просмотры', 'Заявки', 'Звонки', 'Мессенджеры', 'Почта', 'Скачивания', 'Свои события'], $rows);

        echo '<h2>Каналы за 14 дней</h2><p>Обращения — заявки, звонки, мессенджеры и почта, в том числе на страницах после входа.</p>';
        $rows = [];
        foreach ($data['channels'] as $ch => $v) {
            $rows[] = [Channel::LABELS[$ch] ?? $ch, $v['visits'], $v['leads']];
        }
        self::table(['Канал', 'Визиты', 'Обращения'], $rows);

        echo '<h2>Приём отправок</h2><p style="max-width:760px">Сколько отправок дошло до сайта, сколько записано и сколько отсеяно. '
            . 'Если визиты «пропали», здесь видно, доходят ли посетители до счётчика. Автоматические браузеры — программы: проверки сайта, парсеры.</p>';
        $rows = [];
        foreach ($data['intake'] as $day => $v) {
            if ($v['in'] > 0) {
                $rows[] = [$date($day), $v['in'], $v['ok'], $v['bot'], $v['wd'], $v['other'], $v['via_f'], $v['limit']];
            }
        }
        self::table(['Дата', 'Дошло', 'Записано', 'Роботы', 'Автоматические браузеры', 'Прочие отказы', 'Запасным способом', 'Сведено в «другое»'], $rows);
    }

    /** @param array<string, mixed> $s */
    private static function renderSettings(array $s): void
    {
        echo '<h2>Настройки</h2>';
        self::formStart('settings');
        echo '<table class="form-table" role="presentation"><tbody>';

        $options = '';
        foreach (\DateTimeZone::listIdentifiers() as $zone) {
            $options .= '<option value="' . esc_attr($zone) . '"' . selected($s['timezone'], $zone, false) . '>' . esc_html($zone) . '</option>';
        }
        if (!in_array($s['timezone'], \DateTimeZone::listIdentifiers(), true)) {
            $options = '<option value="' . esc_attr($s['timezone']) . '" selected>' . esc_html($s['timezone']) . '</option>' . $options;
        }
        self::row('Часовой пояс отчётов', '<select name="timezone">' . $options . '</select>');
        self::row('Срок хранения', '<input type="number" min="1" max="3650" name="retention_days" value="' . esc_attr((string) $s['retention_days']) . '" class="small-text"> дней — более старые данные удаляются раз в сутки');
        self::row('Защита от накрутки', '<input type="number" min="0" name="max_new_rows" value="' . esc_attr((string) $s['max_new_rows']) . '" class="regular-text"> новых строк в час<p class="description">Повторы уже известных страниц, каналов и меток считаются всегда. Новые значения сверх этого числа сводятся в «(другое)» — так накрутка не раздует базу и не остановит учёт. 0 — без ограничения.</p>');
        self::row('Сотрудники сайта', self::checkbox('exclude_staff', $s['exclude_staff'], 'Не считать тех, кто может редактировать записи (по проверочной ссылке — считаются как проверка)'));

        $formsMode = $s['forms'] === 'none' ? 'none' : ($s['forms'] === '' ? 'all' : 'selector');
        $forms = '';
        foreach (['all' => 'Все формы, кроме поиска', 'selector' => 'Только формы по CSS-селектору:', 'none' => 'Не считать формы автоматически'] as $value => $label) {
            $forms .= '<label style="display:block;margin:4px 0"><input type="radio" name="forms_mode" value="' . esc_attr($value) . '"' . checked($formsMode, $value, false) . '> ' . esc_html($label);
            if ($value === 'selector') {
                $forms .= ' <input type="text" name="forms_selector" class="regular-text code" value="' . esc_attr($formsMode === 'selector' ? $s['forms'] : '') . '" placeholder=".lead-form">';
            }
            $forms .= '</label>';
        }
        $forms .= '<p class="description">Contact Form 7, WPForms, Elementor и Fluent Forms считаются по успешной отправке, остальные формы — по нажатию «Отправить».</p>';
        self::row('Заявки из форм', $forms);
        self::row('Страницы «Спасибо»', '<input type="text" name="thanks" class="regular-text code" value="' . esc_attr($s['thanks']) . '" placeholder="/spasibo, /thank-you"><p class="description">Начала адресов через запятую. Заход на такую страницу считается заявкой. Если форма ведёт на неё после отправки, исключите эту форму из автоматического учёта (селектор или «Не считать формы автоматически»), иначе заявка посчитается дважды.</p>');
        self::row('Исключения', '<input type="text" name="ignore" class="regular-text code" value="' . esc_attr($s['ignore']) . '" placeholder="footer .credits"><p class="description">CSS-селектор: клики и формы внутри этих элементов не считаются. Например, ссылка на Telegram студии в подвале.</p>');
        self::row('Сайт-приложение', self::checkbox('spa', $s['spa'], 'Считать смену страницы без перезагрузки (history.pushState)'));
        self::row('Свои события', self::checkbox('custom_events', $s['custom_events'], 'Принимать события из кода сайта: <code>tikho(\'callback\')</code> и атрибут <code>data-tikho-event</code>'));

        $receiver = '';
        foreach (['fast' => 'Быстрый — отдельный файл плагина, WordPress загружается без тем и плагинов (рекомендуется)', 'rest' => 'Через REST API WordPress — если хостинг или защита сайта блокирует файлы плагинов'] as $value => $label) {
            $receiver .= '<label style="display:block;margin:4px 0"><input type="radio" name="receiver" value="' . esc_attr($value) . '"' . checked($s['receiver'], $value, false) . '> ' . esc_html($label) . '</label>';
        }
        $receiver .= '<p class="description">Сейчас: <code>' . esc_html(Plugin::endpoint($s)) . '</code></p>';
        self::row('Приём отправок', $receiver);
        self::row('Свои домены', '<textarea name="allowed_hosts" rows="2" class="regular-text code">' . esc_textarea(implode("\n", $s['allowed_hosts'])) . '</textarea><p class="description">По одному в строке. Отправки со страниц других сайтов не принимаются. Пусто — принимать с любых.</p>');
        self::row('Роботы', '<textarea name="bots" rows="5" class="large-text code">' . esc_textarea(implode("\n", $s['bots'])) . '</textarea><p class="description">Слова в строке браузера, по одному в строке. Такие отправки не записываются, а видны в учёте приёма.</p>');

        echo '</tbody></table>';
        submit_button('Сохранить настройки');
        echo '</form>';
        self::formStart('bots_default');
        submit_button('Вернуть список роботов по умолчанию', 'secondary', 'submit', false);
        echo '</form>';
    }

    /** @param array<string, mixed> $s */
    private static function renderExport(array $s): void
    {
        $url = rest_url('tikho/v1/export');
        echo '<h2>Выгрузка</h2><p style="max-width:760px">Счётчики по часам в JSON — для дашборда, таблиц и проверок. Ключ — в заголовке <code>X-Tikho-Key</code> '
            . 'или параметре <code>key</code>. Параметры: <code>from</code> и <code>to</code> — даты ГГГГ-ММ-ДД, <code>format=summary</code> — короткая сводка, <code>test=1</code> — с проверочными.</p>';
        echo '<p>Адрес: <code>' . esc_html($url) . '</code></p>';
        echo '<p>Ключ выгрузки: <input type="text" readonly class="regular-text code" value="' . esc_attr((string) $s['export_key']) . '" onclick="this.select()"></p>';
        self::formStart('keys');
        submit_button('Сменить ключи проверки и выгрузки', 'secondary', 'submit', false);
        echo '</form>';
    }

    private static function formStart(string $do, string $style = '', string $confirm = ''): void
    {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"' . ($style !== '' ? ' style="' . esc_attr($style) . '"' : '')
            . ($confirm !== '' ? ' onsubmit="return confirm(' . esc_attr((string) wp_json_encode($confirm)) . ')"' : '') . '>';
        wp_nonce_field(self::ACTION);
        echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '"><input type="hidden" name="do" value="' . esc_attr($do) . '">';
    }

    private static function row(string $label, string $html): void
    {
        echo '<tr><th scope="row">' . esc_html($label) . '</th><td>' . $html . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- $html собран с экранированием выше
    }

    private static function checkbox(string $name, bool $checked, string $label): string
    {
        return '<label><input type="checkbox" name="' . esc_attr($name) . '" value="1"' . checked($checked, true, false) . '> ' . wp_kses($label, ['code' => []]) . '</label>';
    }

    /**
     * @param list<string> $head
     * @param list<list<int|string>> $rows
     */
    private static function table(array $head, array $rows): void
    {
        if ($rows === []) {
            echo '<p><i>Пока пусто.</i></p>';
            return;
        }
        echo '<table class="widefat striped" style="max-width:1000px"><thead><tr>';
        foreach ($head as $cell) {
            echo '<th>' . esc_html($cell) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($rows as $row) {
            echo '<tr>';
            foreach ($row as $cell) {
                echo '<td>' . esc_html((string) $cell) . '</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table>';
    }
}
