<?php
/**
 * Подготовка тестового WordPress (вызывает test_plugin.py):
 *   php setup.php install  <папка WordPress> <адрес сайта>
 *   php setup.php activate <папка WordPress> <адрес сайта>   → JSON с номерами тестовых страниц
 *   php setup.php eval     <папка WordPress> <адрес сайта> <файл с PHP-кодом>
 */
declare(strict_types=1);

// Имена с префиксом: WordPress хранит свои объекты в глобальных $wp, $page и других.
[, $tikhoStep, $tikhoDir, $tikhoUrl] = $argv;
$tikhoParts = parse_url($tikhoUrl);
$_SERVER['HTTP_HOST'] = $tikhoParts['host'] . (isset($tikhoParts['port']) ? ':' . $tikhoParts['port'] : '');
$_SERVER['SERVER_NAME'] = $tikhoParts['host'];
$_SERVER['SERVER_PORT'] = (string) ($tikhoParts['port'] ?? 80);
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REQUEST_METHOD'] = 'GET';

if ($tikhoStep === 'install') {
    define('WP_INSTALLING', true);
    require $tikhoDir . '/wp-load.php';
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    wp_install('Тестовый сайт', 'admin', 'admin@example.org', false, '', 'tikho-test-password');
    update_option('siteurl', $tikhoUrl);
    update_option('home', $tikhoUrl);
    update_option('timezone_string', 'Europe/Moscow');
    echo "ok\n";
    exit;
}

require $tikhoDir . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

if ($tikhoStep === 'activate') {
    foreach (['contact-form-7/wp-contact-form-7.php', 'tikho/tikho.php'] as $tikhoPlugin) {
        $tikhoResult = activate_plugin($tikhoPlugin);
        if (is_wp_error($tikhoResult)) {
            fwrite(STDERR, $tikhoPlugin . ': ' . $tikhoResult->get_error_message() . "\n");
            exit(1);
        }
    }
    kses_remove_filters();
    $tikhoForms = get_posts(['post_type' => 'wpcf7_contact_form', 'numberposts' => 1]);
    $tikhoCf7 = $tikhoForms ? (int) $tikhoForms[0]->ID : 0;
    $tikhoPage = static function (string $title, string $content): int {
        return (int) wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => $title, 'post_content' => $content]);
    };
    echo json_encode([
        'cf7_form' => $tikhoCf7,
        'contacts' => $tikhoPage('Контакты', '<a id="phone" href="tel:+79000001234">Позвонить</a>[contact-form-7 id="' . $tikhoCf7 . '"]'),
        'builders' => $tikhoPage('Конструкторы', '<form class="elementor-form" name="Заявка с главной" onsubmit="return false"><button id="send-elementor">Отправить</button></form>'
            . '<form class="wpforms-form" id="wpforms-form-12" onsubmit="return false"><button id="send-wpforms">Отправить</button></form>'
            . '<form id="plain-form" onsubmit="return false"><button id="send-plain">Отправить</button></form>'),
    ]) . "\n";
    exit;
}

if ($tikhoStep === 'eval') {
    $tikhoCode = (string) file_get_contents($argv[4]);
    $tikhoResult = (static function () use ($tikhoCode) {
        return eval($tikhoCode);
    })();
    echo json_encode($tikhoResult, JSON_UNESCAPED_UNICODE) . "\n";
    exit;
}

fwrite(STDERR, "Неизвестный шаг: $tikhoStep\n");
exit(1);
