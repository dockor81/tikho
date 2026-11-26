<?php
/**
 * Сборка отдельного приёмника: php tools/build-receiver.php
 * Результат: build/tikho-receiver/ и build/tikho-receiver-ВЕРСИЯ.zip (для загрузки на хостинг).
 */
declare(strict_types=1);

require __DIR__ . '/build-lib.php';

$root = dirname(__DIR__);
$receiver = $root . '/build/tikho-receiver';
$version = tikhoVersion($root);

tikhoRemoveTree($receiver);
tikhoCopyTree($root . '/receiver', $receiver);
tikhoRemoveTree($receiver . '/config.php');           // свои настройки в сборку не попадают
foreach (glob($receiver . '/data/*.sqlite*') ?: [] as $file) {
    unlink($file);
}
tikhoCopyTree($root . '/src/php', $receiver . '/core');
$script = tikhoScript($root, $receiver . '/tikho.js');
copy($root . '/LICENSE', $receiver . '/LICENSE');
file_put_contents($receiver . '/core/.htaccess', "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n");

$count = tikhoZip($receiver, $root . "/build/tikho-receiver-$version.zip");
echo "Приёмник $version: build/tikho-receiver/ и build/tikho-receiver-$version.zip ($count файлов), скрипт $script\n";
