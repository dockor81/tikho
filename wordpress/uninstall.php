<?php
/**
 * Удаление плагина (не отключение): таблицы и настройки tikho удаляются.
 * При отключении данные сохраняются.
 */

defined('WP_UNINSTALL_PLUGIN') || exit;

require_once __DIR__ . '/core/autoload.php';
require_once __DIR__ . '/includes/Settings.php';
require_once __DIR__ . '/includes/WpdbStore.php';

(new Tikho\WordPress\WpdbStore($GLOBALS['wpdb']))->uninstall();
delete_option(Tikho\WordPress\Settings::OPTION);
delete_option(Tikho\WordPress\Settings::DB_OPTION);
wp_clear_scheduled_hook('tikho_cleanup');
