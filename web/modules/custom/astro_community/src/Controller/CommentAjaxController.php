<?php

declare(strict_types=1);

namespace Drupal\astro_community\Controller;

use Drupal\astro_community\Service\CommunityManager;
use Drupal\comment\CommentInterface;
use Drupal\Component\Utility\Unicode;
use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * AJAX-отправка нового комментария или ответа.
 *
 * Прогрессивное улучшение: обычная форма продолжает работать через Form API,
 * а JavaScript шлёт сюда содержимое формы и получает JSON. Валидация и
 * антиспам общие с формой (astro_community.manager), CSRF-токен свой.
 */
final class CommentAjaxController extends ControllerBase {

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
   * Обрабатывает отправку комментария/ответа через AJAX.
   */
  public function submit(Request $request): JsonResponse {
    $account = $this->currentUser();
    if (!$account->isAuthenticated()) {
      return $this->error('Войдите, чтобы оставить комментарий.', 403);
    }

    $context = json_decode((string) $request->request->get('astro_community_ajax', ''), TRUE);
    if (!is_array($context)) {
      return $this->error('Не удалось обработать запрос. Обновите страницу и попробуйте снова.', 400);
    }

    $token = (string) $request->request->get('astro_community_ajax_token', '');
    if (!$this->csrfToken->validate($token, 'astro_community:ajax:comment')) {
      return $this->error('Сессия устарела. Обновите страницу и попробуйте снова.', 403);
    }

    $entity_type = (string) ($context['entity_type'] ?? '');
    $entity_id = (int) ($context['entity_id'] ?? 0);
    $field_name = (string) ($context['field_name'] ?? '');
    $pid = (int) ($context['pid'] ?? 0);
    $sort = (string) ($context['sort'] ?? 'new');
    if (!in_array($sort, ['new', 'old', 'popular'], TRUE)) {
      $sort = 'new';
    }

    if ($entity_type !== 'node' || $entity_id <= 0 || $field_name === '') {
      return $this->error('Не удалось обработать запрос. Обновите страницу и попробуйте снова.', 400);
    }

    $storage = $this->entityTypeManager()->getStorage('comment');
    $node = $this->entityTypeManager()->getStorage('node')->load($entity_id);
    if (!$node instanceof NodeInterface || !$node->isPublished() || !$node->hasField($field_name)) {
      return $this->error('Материал недоступен для комментирования.', 404);
    }
    if (!$node->access('view', $account)) {
      return $this->error('У вас нет прав на это действие.', 403);
    }
    if ((int) $node->get($field_name)->status !== 2 && !$account->hasPermission('administer comments')) {
      return $this->error('Комментирование этого материала закрыто.', 403);
    }

    // Проверяем родителя: удалённый/скрытый/второй уровень отвечать нельзя.
    if ($pid > 0) {
      $parent = $storage->load($pid);
      if (!$parent instanceof CommentInterface || (int) $parent->getCommentedEntityId() !== $entity_id) {
        return $this->error('Комментарий не найден. Возможно, его уже удалили.', 404);
      }
      if ($this->communityManager->isDeleted($pid)) {
        return $this->error('Комментарий удалён, отвечать на него нельзя.', 403);
      }
      if (!$parent->isPublished()) {
        return $this->error('Комментарий скрыт модератором, отвечать на него нельзя.', 403);
      }
      if ($this->communityManager->getCommentDepth($parent) >= 2) {
        return $this->error('На этот комментарий уже нельзя ответить: ответы вкладываются не глубже двух уровней. Ответьте на комментарий выше.', 422);
      }
    }

    $raw = (string) $request->request->get('body', '');
    if ($raw === '') {
      $raw = (string) $request->request->get('comment_body', '');
    }

    $is_moderator = $account->hasPermission('administer comments') || $account->hasPermission('moderate comments');
    $errors = $this->communityManager->validateCommentText(
      $raw,
      (int) $account->id(),
      NULL,
      !$is_moderator,
      !$is_moderator,
    );
    if ($errors !== []) {
      $messages = array_values(array_map(static fn($error): string => (string) $error, $errors));
      return new JsonResponse([
        'ok' => FALSE,
        'errors' => $messages,
        'message' => implode(' ', $messages),
      ]);
    }

    $plain = $this->communityManager->plainText($raw);
    $subject = (string) Unicode::truncate($plain, 29, TRUE, TRUE);
    if ($subject === '') {
      $subject = (string) new \Drupal\Core\StringTranslation\TranslatableMarkup('(No subject)');
    }
    $format = $account->hasPermission('use text format filtered_html') ? 'filtered_html' : 'plain_text';

    try {
      $values = [
        'entity_type' => 'node',
        'entity_id' => $entity_id,
        'field_name' => $field_name,
        'comment_type' => 'comment',
        'uid' => (int) $account->id(),
        'name' => '',
        'subject' => $subject,
        'comment_body' => ['value' => $raw, 'format' => $format],
        'status' => 1,
      ];
      if ($pid > 0) {
        $values['pid'] = $pid;
      }
      /** @var \Drupal\comment\CommentInterface $comment */
      $comment = $storage->create($values);
      $comment->save();
    }
    catch (\Throwable $e) {
      $this->logger('astro_community')->error('Не удалось сохранить комментарий через AJAX: @message', [
        '@message' => $e->getMessage(),
      ]);
      return $this->error('Не удалось отправить комментарий. Попробуйте ещё раз.', 500);
    }

    $cid = (int) $comment->id();
    $published = $comment->isPublished();
    $is_reply = $pid > 0;
    if ($published) {
      $message = $is_reply ? 'Ответ опубликован.' : 'Комментарий опубликован.';
    }
    else {
      $message = $is_reply
        ? 'Ответ отправлен на проверку. Он появится в обсуждении после одобрения модератором.'
        : 'Комментарий отправлен на проверку. Он появится в обсуждении после одобрения модератором.';
    }

    $query = [];
    $anchor = NULL;
    if ($published) {
      $include_unpublished = $account->hasPermission('administer comments');
      $page = $this->communityManager->getDisplayPage($comment, $sort, $include_unpublished);
      if ($page > 0) {
        $query['page'] = $page;
      }
      $anchor = 'comment-' . $cid;
    }
    if ($sort !== $this->communityManager->getDefaultSort()) {
      $query['sort'] = $sort;
    }
    $url = Url::fromRoute('entity.node.canonical', ['node' => $entity_id], ['query' => $query])->toString();

    return new JsonResponse([
      'ok' => TRUE,
      'cid' => $cid,
      'pending' => !$published,
      'message' => $message,
      'url' => $url,
      'anchor' => $anchor,
    ]);
  }

  /**
   * JSON-ответ с ошибкой.
   */
  private function error(string $message, int $status): JsonResponse {
    $response = new JsonResponse([
      'ok' => FALSE,
      'errors' => [$message],
      'message' => $message,
    ], $status);
    $response->headers->set('Cache-Control', 'no-store, private');
    return $response;
  }

}
