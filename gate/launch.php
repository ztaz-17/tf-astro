<?php

declare(strict_types=1);

/**
 * @file
 * JSON с датой запуска для обратного счётчика на заглушке.
 */

require __DIR__ . '/lib.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');

echo json_encode([
  'launch_at' => astro_gate_get_launch_at(),
  'timestamp' => astro_gate_get_launch_timestamp(),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
