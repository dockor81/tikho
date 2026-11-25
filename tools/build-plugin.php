<?php
/**
 * Сборка плагина WordPress: php tools/build-plugin.php
 * Результат: build/tikho/ (папка плагина) и build/tikho-ВЕРСИЯ.zip (для загрузки в WordPress).
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$build = $root . '/build';
$plugin = $build . '/tikho';

function removeTree(string $path): void
{
    if (!file_exists($path)) {
        return;
    }
    if (is_file($path) || is_link($path)) {
        unlink($path);
        return;
    }
    foreach (scandir($path) ?: [] as $item) {
        if ($item !== '.' && $item !== '..') {
            removeTree($path . '/' . $item);
        }
    }
    rmdir($path);
}

function copyTree(string $from, string $to): void
{
    if (is_dir($from)) {
        if (!is_dir($to)) {
            mkdir($to, 0755, true);
        }
        foreach (scandir($from) ?: [] as $item) {
            if ($item !== '.' && $item !== '..') {
                copyTree($from . '/' . $item, $to . '/' . $item);
            }
        }
        return;
    }
    copy($from, $to);
}

preg_match('/^\s*\*\s*Version:\s*(\S+)/m', (string) file_get_contents($root . '/wordpress/tikho.php'), $m);
$version = $m[1] ?? '0.0.0';

removeTree($plugin);
copyTree($root . '/wordpress', $plugin);
copyTree($root . '/src/php', $plugin . '/core');
mkdir($plugin . '/assets', 0755, true);
copy($root . '/src/tikho.js', $plugin . '/assets/tikho.js');
copy($root . '/LICENSE', $plugin . '/LICENSE');

$zipPath = $build . '/tikho-' . $version . '.zip';
removeTree($zipPath);
$zip = new ZipArchive();
if ($zip->open($zipPath, ZipArchive::CREATE) !== true) {
    fwrite(STDERR, "Не удалось создать $zipPath\n");
    exit(1);
}
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($plugin, FilesystemIterator::SKIP_DOTS));
$list = [];
foreach ($files as $file) {
    $list[] = substr($file->getPathname(), strlen($build) + 1);
}
sort($list);
foreach ($list as $name) {
    $zip->addFile($build . '/' . $name, $name);
}
$zip->close();

echo "Плагин $version: build/tikho/ и build/tikho-$version.zip (" . count($list) . " файлов)\n";
