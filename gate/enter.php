<?php

declare(strict_types=1);

/**
 * @file
 * Приём пароля заглушки: ставит cookie и уводит на /tf/.
 */

require __DIR__ . '/lib.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
  http_response_code(405);
  header('Allow: POST');
  exit;
}

$pass = isset($_POST['pass']) && is_string($_POST['pass']) ? $_POST['pass'] : '';
$hash = astro_gate_get_hash();

$valid = $pass !== '' && $hash !== '' && hash_equals($hash, hash('sha256', $pass));

if ($valid) {
  astro_gate_set_cookie(astro_gate_token($hash));
  header('Location: /tf/', TRUE, 302);
  exit;
}

header('Location: /?need_access=1#gate-access', TRUE, 302);
exit;
