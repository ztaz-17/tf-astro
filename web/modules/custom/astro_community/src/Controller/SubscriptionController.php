<?php

declare(strict_types=1);

namespace Drupal\astro_community\Controller;

use Drupal\astro_community\Service\CommunityManager;
use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Controller\ControllerBase;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Переключает подписку на обсуждение материала.
 *
 * POST /comment/subscribe/{node}. Для AJAX возвращает JSON, без JS -
 * редирект обратно к обсуждению.
 */
final class SubscriptionController extends ControllerBase {

  public function __construct(
    private readonly CommunityManager $communityManager,
    private readonly CsrfTokenGenerator $csrfToken,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('astro_community.manager'),
      $container->get('csrf_token'),
    );
  }

  /**
   * Обрабатывает переключение подписки.
   */
  public function toggle(Request $request, NodeInterface $node): Response {
    $nid = (int) $node->id();
    $account = $this->currentUser();
    $isAjax = $this->isAjax($request);
    $fallback = $node->toUrl()->toString() . '#comments';

    if (!$account->isAuthenticated() || $nid <= 0) {
      return $this->error($isAjax, 'Войдите, чтобы следить за обсуждением.', 403, $fallback);
    }
    if (!$node->isPublished()) {
      return $this->error($isAjax, 'Не удалось изменить подписку. Попробуйте ещё раз.', 404, $fallback);
    }

    $token = (string) $request->request->get('_csrf_token', '');
    if (!$this->csrfToken->validate($token, 'astro_community:subscribe:' . $nid)) {
      return $this->error($isAjax, 'Сессия устарела. Обновите страницу и попробуйте снова.', 403, $fallback);
    }

    $subscribed = $this->communityManager->toggleSubscription($nid, (int) $account->id());
    $message = $subscribed ? 'Вы подписались на обсуждение.' : 'Вы отписались от обсуждения.';

    if ($isAjax) {
      $response = new JsonResponse([
        'subscribed' => $subscribed,
        'message' => $message,
      ]);
      $response->headers->set('Cache-Control', 'no-store, private');
      return $response;
    }

    $this->messenger()->addStatus($message);
    $redirect = $this->safeRedirect($request, $fallback) . '#comments';

    return new RedirectResponse($redirect);
  }

  /**
   * AJAX-ли это запрос.
   */
  private function isAjax(Request $request): bool {
    return strtolower((string) $request->headers->get('X-Requested-With', '')) === 'xmlhttprequest'
      || $request->query->get('_format') === 'json';
  }

  /**
   * Ответ об ошибке для AJAX и обычной формы.
   */
  private function error(bool $isAjax, string $message, int $status, string $fallback): Response {
    if ($isAjax) {
      $response = new JsonResponse(['error' => $message], $status);
      $response->headers->set('Cache-Control', 'no-store, private');
      return $response;
    }

    $this->messenger()->addError($message);
    return new RedirectResponse($fallback);
  }

  /**
   * Проверяет локальный адрес возврата из скрытого поля redirect.
   */
  private function safeRedirect(Request $request, string $fallback): string {
    $redirect = (string) $request->request->get('redirect', '');
    if ($redirect === '' || !str_starts_with($redirect, '/') || str_starts_with($redirect, '//')
      || str_contains($redirect, '\\') || strlen($redirect) > 2000
      || preg_match('/[\x00-\x1F\x7F]/', $redirect)
      || preg_match('/^[a-z][a-z0-9+.-]*:/i', $redirect)) {
      return $fallback;
    }

    return $redirect;
  }

}
