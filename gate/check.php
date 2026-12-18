<?php

declare(strict_types=1);

/**
 * @file
 * Совместимость со старой проверкой auth_request: доступ открыт всем,
 * поэтому проверка всегда разрешает запрос. В новой конфигурации nginx
 * auth_request для /tf/ уже не используется.
 */

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
http_response_code(204);
exit;
