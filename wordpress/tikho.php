<?php
/**
 * Plugin Name:       tikho — обезличенный счётчик
 * Plugin URI:        https://github.com/dockor81/tikho
 * Description:       Визиты, просмотры и обращения по каналам без cookie и идентификаторов: заявки, звонки, мессенджеры, скачивания. Учёт отсеянных роботов и приёма отправок.
 * Version:           0.1.4
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            dockor81
 * Author URI:        https://github.com/dockor81
 * License:           MIT
 * License URI:       https://opensource.org/licenses/MIT
 * Text Domain:       tikho
 */

defined('ABSPATH') || exit;

const TIKHO_VERSION = '0.1.4';
const TIKHO_FILE = __FILE__;

require_once __DIR__ . '/core/autoload.php';

spl_autoload_register(static function (string $class): void {
    $prefix = 'Tikho\\WordPress\\';
    if (strpos($class, $prefix) !== 0) {
        return;
    }
    $file = __DIR__ . '/includes/' . substr($class, strlen($prefix)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

register_activation_hook(__FILE__, [Tikho\WordPress\Plugin::class, 'activate']);
register_deactivation_hook(__FILE__, [Tikho\WordPress\Plugin::class, 'deactivate']);
Tikho\WordPress\Plugin::boot();
