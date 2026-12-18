<?php

declare(strict_types=1);

namespace Drupal\astro_community\Controller;

use Drupal\astro_community\Service\CommunityManager;
use Drupal\comment\CommentInterface;
use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Переключает лайк комментария.
 *
 * POST /comment/{comment}/like. Работает как AJAX-эндпоинт (возвращает JSON
 * с состоянием и счётчиком) и как обычная форма без JavaScript (редирект
 * обратно с сообщением). CSRF-токен проверяется вручную, чтобы форма без JS
 * и fetch с JS пользовались одним и тем же маршрутом.
 */
final class LikeController extends ControllerBase {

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
   * Обрабатывает переключение лайка.
   */
  public function toggle(Request $request, CommentInterface $comment): Response {
    $cid = (int) $comment->id();
    $account = $this->currentUser();
    $isAjax = $this->isAjax($request);

    if (!$account->isAuthenticated() || $cid <= 0) {
      return $this->error($request, $isAjax, 'Войдите, чтобы отметить комментарий.', 403);
    }

    // Комментарий мог измениться между загрузкой страницы и запросом.
    $fresh = $this->entityTypeManager()->getStorage('comment')->load($cid);
    if (!$fresh instanceof CommentInterface) {
      return $this->error($request, $isAjax, 'Комментарий не найден. Возможно, его уже удалили.', 404);
    }
    if ($this->communityManager->isDeleted($cid)) {
      return $this->error($request, $isAjax, 'Комментарий удалён. Действие недоступно.', 403);
    }
    if (!$fresh->isPublished()) {
      return $this->error($request, $isAjax, 'Комментарий скрыт модератором. Действие недоступно.', 403);
    }

    $token = (string) $request->request->get('_csrf_token', '');
    if (!$this->csrfToken->validate($token, 'astro_community:like:' . $cid)) {
      return $this->error($request, $isAjax, 'Сессия устарела. Обновите страницу и попробуйте снова.', 403);
    }

    $result = $this->communityManager->toggleLike($cid, (int) $account->id());
    $message = $result['liked'] ? 'Спасибо, отметили.' : 'Отметка снята.';

    if ($isAjax) {
      $response = new JsonResponse([
        'liked' => $result['liked'],
        'count' => $result['count'],
        'message' => $message,
      ]);
      $response->headers->set('Cache-Control', 'no-store, private');
      return $response;
    }

    $this->messenger()->addStatus($message);
    $redirect = $this->safeRedirect($request, '/') . '#comment-' . $cid;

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
  private function error(Request $request, bool $isAjax, string $message, int $status): Response {
    if ($isAjax) {
      $response = new JsonResponse(['error' => $message], $status);
      $response->headers->set('Cache-Control', 'no-store, private');
      return $response;
    }

    $this->messenger()->addError($message);
    return new RedirectResponse($this->safeRedirect($request, '/'));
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
