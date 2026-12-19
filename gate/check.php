<?php

declare(strict_types=1);

/**
 * @file
 * Внутренняя проверка cookie для nginx auth_request.
 *
 * 204 - доступ разрешён, 401 - доступа нет (nginx уводит на заглушку).
 */

require __DIR__ . '/lib.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$token = isset($_COOKIE[ASTRO_GATE_COOKIE]) && is_string($_COOKIE[ASTRO_GATE_COOKIE])
  ? $_COOKIE[ASTRO_GATE_COOKIE]
  : NULL;
$hash = astro_gate_get_hash();

if (astro_gate_verify($token, $hash)) {
  http_response_code(204);
  exit;
}

http_response_code(401);
exit;
