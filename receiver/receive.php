<?php
/** Приём отправок со страниц сайта. */
declare(strict_types=1);

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}
require __DIR__ . '/bootstrap.php';
Tikho\Standalone\App::receive();
