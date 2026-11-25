<?php
/**
 * Общие функции сборки: копирование папок, zip-архив, версия продукта.
 */
declare(strict_types=1);

function tikhoRemoveTree(string $path): void
{
    if (!file_exists($path) && !is_link($path)) {
        return;
    }
    if (is_file($path) || is_link($path)) {
        unlink($path);
        return;
    }
    foreach (scandir($path) ?: [] as $item) {
        if ($item !== '.' && $item !== '..') {
            tikhoRemoveTree($path . '/' . $item);
        }
    }
    rmdir($path);
}

function tikhoCopyTree(string $from, string $to): void
{
    if (is_dir($from)) {
        if (!is_dir($to)) {
            mkdir($to, 0755, true);
        }
        foreach (scandir($from) ?: [] as $item) {
            if ($item !== '.' && $item !== '..') {
                tikhoCopyTree($from . '/' . $item, $to . '/' . $item);
            }
        }
        return;
    }
    copy($from, $to);
}

/** Архив папки $folder (внутри архива — сама папка). Возвращает число файлов. */
function tikhoZip(string $folder, string $zipPath): int
{
    tikhoRemoveTree($zipPath);
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE) !== true) {
        fwrite(STDERR, "Не удалось создать $zipPath\n");
        exit(1);
    }
    $base = dirname($folder);
    $names = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $names[] = substr($file->getPathname(), strlen($base) + 1);
    }
    sort($names);
    foreach ($names as $name) {
        $zip->addFile($base . '/' . $name, $name);
    }
    $zip->close();
    return count($names);
}

/** Версия продукта — из заголовка плагина WordPress. */
function tikhoVersion(string $root): string
{
    preg_match('/^\s*\*\s*Version:\s*(\S+)/m', (string) file_get_contents($root . '/wordpress/tikho.php'), $m);
    return $m[1] ?? '0.0.0';
}
