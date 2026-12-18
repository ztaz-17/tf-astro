<?php

declare(strict_types=1);

namespace Drupal\astro_notify;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\filter\FilterFormatRepositoryInterface;
use Drupal\user\UserInterface;

/**
 * Создаёт уведомления и управляет отметками о прочтении.
 */
final class NotificationManager implements NotificationManagerInterface {

  /**
   * Конструктор сервиса.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly FilterFormatRepositoryInterface $filterFormatRepository,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function create(int $uid, string $category, string $title, ?string $body = NULL, ?string $link = NULL): NotificationInterface {
    $title = trim($title);
    if ($title === '') {
      throw new \InvalidArgumentException('Заголовок уведомления не может быть пустым.');
    }

    $user = $this->entityTypeManager->getStorage('user')->load($uid);
    if (!$user instanceof UserInterface) {
      throw new \InvalidArgumentException(sprintf('Пользователь %d не найден.', $uid));
    }

    $category = trim($category);
    if ($category === '') {
      $category = 'system';
    }

    $values = [
      'uid' => $uid,
      'category' => $category,
      'title' => $title,
      'link' => $link !== NULL ? trim($link) : '',
      'status' => TRUE,
    ];

    // Текст пишем в формате сайта по умолчанию: так поле остаётся корректным
    // для будущих обработчиков и представлений.
    if ($body !== NULL && $body !== '') {
      $values['body'] = [
        'value' => $body,
        'format' => $this->filterFormatRepository->getFallbackFormatId(),
      ];
    }

    $storage = $this->entityTypeManager->getStorage('notification');
    /** @var \Drupal\astro_notify\NotificationInterface $notification */
    $notification = $storage->create($values);
    $notification->save();

    return $notification;
  }

  /**
   * {@inheritdoc}
   */
  public function getUnreadCount(int $uid): int {
    if ($uid <= 0) {
      return 0;
    }

    $count = $this->entityTypeManager->getStorage('notification')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('uid', $uid)
      ->condition('status', 1)
      ->count()
      ->execute();

    return (int) $count;
  }

  /**
   * {@inheritdoc}
   */
  public function markRead(NotificationInterface $entity, int $uid): void {
    // Чужое уведомление отметить нельзя, даже если объект пришёл извне.
    if ($uid <= 0 || (int) $entity->getOwnerId() !== $uid || !$entity->isUnread()) {
      return;
    }

    $entity->set('status', FALSE);
    $entity->save();
  }

  /**
   * {@inheritdoc}
   */
  public function markAllRead(int $uid): void {
    if ($uid <= 0) {
      return;
    }

    $storage = $this->entityTypeManager->getStorage('notification');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('uid', $uid)
      ->condition('status', 1)
      ->execute();

    if (empty($ids)) {
      return;
    }

    /** @var \Drupal\astro_notify\NotificationInterface $notification */
    foreach ($storage->loadMultiple($ids) as $notification) {
      if ($notification->isUnread()) {
        $notification->set('status', FALSE);
        $notification->save();
      }
    }
  }

}
