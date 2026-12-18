<?php

declare(strict_types=1);

/**
 * @file
 * Совместимость со старой ссылкой /gate/enter: заглушка теперь без пароля,
 * любой запрос просто уводит на сайт /tf/.
 */

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');
header('Location: /tf/', TRUE, 302);
exit;
