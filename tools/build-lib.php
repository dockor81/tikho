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

/**
 * Скрипт для страниц в сборку: сжатый terser, если он есть (первая строка с лицензией сохраняется).
 * Без terser кладёт исходник как есть; с TIKHO_REQUIRE_MINIFY=1 (сборка релиза) без terser — ошибка.
 */
function tikhoScript(string $root, string $dest): string
{
    $source = $root . '/src/tikho.js';
    $terser = trim((string) shell_exec('command -v terser 2>/dev/null'));
    if ($terser !== '') {
        $command = escapeshellarg($terser) . ' ' . escapeshellarg($source)
            . ' --compress --mangle --comments ' . escapeshellarg('/^!/') . ' --output ' . escapeshellarg($dest) . ' 2>&1';
        exec($command, $output, $code);
        if ($code !== 0 || !is_file($dest) || filesize($dest) === 0) {
            fwrite(STDERR, "terser не сработал:\n" . implode("\n", $output) . "\n");
            exit(1);
        }
        return 'сжат terser: ' . filesize($source) . ' → ' . filesize($dest) . ' байт';
    }
    if (getenv('TIKHO_REQUIRE_MINIFY') === '1') {
        fwrite(STDERR, "Для сборки релиза нужен terser: npm install -g terser@5.51.2\n");
        exit(1);
    }
    copy($source, $dest);
    return 'не сжат: нет terser (npm install -g terser@5.51.2)';
}

/** Версия продукта — из заголовка плагина WordPress. */
function tikhoVersion(string $root): string
{
    preg_match('/^\s*\*\s*Version:\s*(\S+)/m', (string) file_get_contents($root . '/wordpress/tikho.php'), $m);
    return $m[1] ?? '0.0.0';
}
