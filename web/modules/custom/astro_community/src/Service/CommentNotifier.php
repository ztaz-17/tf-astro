<?php

declare(strict_types=1);

namespace Drupal\astro_community\Service;

use Drupal\astro_notify\NotificationManagerInterface;
use Drupal\comment\CommentInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;
use Psr\Log\LoggerInterface;

/**
 * Создаёт уведомления о комментариях через astro_notify.
 *
 * События: ответ на мой комментарий, упоминание, новый комментарий в
 * подписанном обсуждении. Настройки профиля получателя учитываются.
 * Одному получателю по одному комментарию уходит одно уведомление:
 * приоритет - ответ, затем упоминание, затем подписка.
 */
final class CommentNotifier {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly MentionResolver $mentionResolver,
    private readonly CommunityManager $manager,
    private readonly NotificationManagerInterface $notificationManager,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Уведомляет о новом опубликованном комментарии.
   */
  public function handleNewComment(CommentInterface $comment): void {
    if (!$comment->isPublished()) {
      return;
    }
    $cid = (int) $comment->id();
    $node = $comment->getCommentedEntity();
    if (!$node instanceof NodeInterface || $cid <= 0) {
      return;
    }
    // Одобрение и восстановление скрытого комментария не должны повторять
    // рассылку: уведомления по комментарию отправляются один раз.
    if ($this->manager->isNotified($cid)) {
      return;
    }
    $nid = (int) $node->id();
    $title = (string) $node->label();
    $authorUid = (int) $comment->getOwnerId();
    $author = $this->authorName($comment);
    $bodyRaw = (string) ($comment->get('comment_body')->value ?? '');
    $excerpt = $this->manager->getExcerpt($bodyRaw);
    $link = '/node/' . $nid . '#comment-' . $cid;

    /** @var array<int, array{title: string, body: string}> $recipients */
    $recipients = [];

    // 1. Ответ на комментарий.
    $parent = $comment->getParentComment();
    if ($parent instanceof CommentInterface) {
      $parentUid = (int) $parent->getOwnerId();
      if ($parentUid > 0 && $parentUid !== $authorUid && $this->isActiveUser($parentUid) && $this->manager->isNotificationEnabled($parentUid, 'replies')) {
        $recipients[$parentUid] = [
          'title' => 'Новый ответ на ваш комментарий',
          'body' => sprintf('Ответ от %s в материале «%s»: %s', $author, $title, $excerpt),
        ];
      }
    }

    // 2. Упоминания.
    foreach ($this->mentionResolver->extractUserIds($bodyRaw) as $uid) {
      if ($uid <= 0 || $uid === $authorUid || isset($recipients[$uid]) || !$this->isActiveUser($uid)) {
        continue;
      }
      if (!$this->manager->isNotificationEnabled($uid, 'mentions')) {
        continue;
      }
      $recipients[$uid] = [
        'title' => 'Вас упомянули в комментарии',
        'body' => sprintf('%s упоминает вас в материале «%s»: %s', $author, $title, $excerpt),
      ];
    }

    // 3. Подписчики обсуждения.
    foreach ($this->manager->getSubscriberUids($nid) as $uid) {
      if ($uid <= 0 || $uid === $authorUid || isset($recipients[$uid]) || !$this->isActiveUser($uid)) {
        continue;
      }
      if (!$this->manager->isNotificationEnabled($uid, 'subscriptions')) {
        continue;
      }
      $recipients[$uid] = [
        'title' => sprintf('Новый комментарий в обсуждении «%s»', $title),
        'body' => sprintf('%s: %s', $author, $excerpt),
      ];
    }

    $this->send($recipients, $link, $cid);
    $this->manager->markNotified($cid);
  }

  /**
   * Уведомляет о новых упоминаниях после редактирования комментария.
   *
   * Ответы и подписки при правке не дублируются.
   */
  public function handleEditedComment(CommentInterface $comment, string $oldBody): void {
    if (!$comment->isPublished()) {
      return;
    }
    $cid = (int) $comment->id();
    $node = $comment->getCommentedEntity();
    if (!$node instanceof NodeInterface || $cid <= 0) {
      return;
    }
    $bodyRaw = (string) ($comment->get('comment_body')->value ?? '');
    if ($bodyRaw === $oldBody) {
      return;
    }
    $oldUids = $this->mentionResolver->extractUserIds($oldBody);
    $newUids = $this->mentionResolver->extractUserIds($bodyRaw);
    $added = array_diff($newUids, $oldUids);
    if ($added === []) {
      return;
    }

    $authorUid = (int) $comment->getOwnerId();
    $author = $this->authorName($comment);
    $title = (string) $node->label();
    $excerpt = $this->manager->getExcerpt($bodyRaw);
    $link = '/node/' . (int) $node->id() . '#comment-' . $cid;

    /** @var array<int, array{title: string, body: string}> $recipients */
    $recipients = [];
    foreach ($added as $uid) {
      $uid = (int) $uid;
      if ($uid <= 0 || $uid === $authorUid || !$this->isActiveUser($uid)) {
        continue;
      }
      if (!$this->manager->isNotificationEnabled($uid, 'mentions')) {
        continue;
      }
      $recipients[$uid] = [
        'title' => 'Вас упомянули в комментарии',
        'body' => sprintf('%s упоминает вас в материале «%s»: %s', $author, $title, $excerpt),
      ];
    }

    $this->send($recipients, $link, $cid);
  }

  /**
   * Отправляет уведомления получателям.
   *
   * @param array<int, array{title: string, body: string}> $recipients
   *   Получатели и тексты.
   */
  private function send(array $recipients, string $link, int $cid): void {
    foreach ($recipients as $uid => $payload) {
      try {
        $this->notificationManager->create($uid, 'comment', $payload['title'], $payload['body'], $link);
      }
      catch (\Throwable $e) {
        $this->logger->warning('Не удалось создать уведомление о комментарии @cid для пользователя @uid: @message', [
          '@cid' => $cid,
          '@uid' => $uid,
          '@message' => $e->getMessage(),
        ]);
      }
    }
  }

  /**
   * Имя автора комментария для текста уведомления.
   */
  private function authorName(CommentInterface $comment): string {
    $name = trim((string) $comment->getAuthorName());
    if ($name !== '') {
      return $name;
    }
    $owner = $comment->getOwner();
    if ($owner instanceof UserInterface) {
      $name = trim((string) $owner->getDisplayName());
    }

    return $name !== '' ? $name : 'Читатель';
  }

  /**
   * Активен ли получатель уведомления.
   */
  private function isActiveUser(int $uid): bool {
    $user = $this->entityTypeManager->getStorage('user')->load($uid);

    return $user instanceof UserInterface && $user->isActive();
  }

}
