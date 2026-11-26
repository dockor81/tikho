<?php
/**
 * Сборка плагина WordPress: php tools/build-plugin.php
 * Результат: build/tikho/ (папка плагина) и build/tikho-ВЕРСИЯ.zip (для загрузки в WordPress).
 */
declare(strict_types=1);

require __DIR__ . '/build-lib.php';

$root = dirname(__DIR__);
$plugin = $root . '/build/tikho';
$version = tikhoVersion($root);

tikhoRemoveTree($plugin);
tikhoCopyTree($root . '/wordpress', $plugin);
tikhoCopyTree($root . '/src/php', $plugin . '/core');
mkdir($plugin . '/assets', 0755, true);
$script = tikhoScript($root, $plugin . '/assets/tikho.js');
file_put_contents($plugin . '/core/.htaccess', "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n");
copy($root . '/LICENSE', $plugin . '/LICENSE');

$count = tikhoZip($plugin, $root . "/build/tikho-$version.zip");
echo "Плагин $version: build/tikho/ и build/tikho-$version.zip ($count файлов), скрипт $script\n";
