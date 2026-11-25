<?php
/** Выгрузка JSON по ключу: export.php?from=2026-11-01&to=2026-11-30, ключ — заголовок X-Tikho-Key или параметр key. */
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
Tikho\Standalone\App::export();
