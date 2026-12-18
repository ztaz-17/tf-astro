<?php

declare(strict_types=1);

namespace Drupal\astro_notify;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\user\EntityOwnerInterface;

/**
 * Интерфейс уведомления пользователя.
 */
interface NotificationInterface extends ContentEntityInterface, EntityOwnerInterface {

  /**
   * Подписи известных категорий уведомлений.
   *
   * Неизвестная категория выводится как есть, чтобы новые события можно было
   * подключать без правки этого списка.
   */
  public const CATEGORY_LABELS = [
    'system' => 'Системное',
    'comment' => 'Комментарий',
    'forum' => 'Форум',
    'contest' => 'Конкурс',
    'achievement' => 'Достижение',
    'game' => 'Игра',
  ];

  /**
   * Возвращает машинное имя категории.
   */
  public function getCategory(): string;

  /**
   * Возвращает человекочитаемую подпись категории.
   */
  public function getCategoryLabel(): string;

  /**
   * Возвращает заголовок уведомления.
   */
  public function getTitleText(): string;

  /**
   * Возвращает текст уведомления или пустую строку.
   */
  public function getBodyText(): string;

  /**
   * Возвращает внутренний путь для перехода или пустую строку.
   */
  public function getLinkPath(): string;

  /**
   * Непрочитано ли уведомление.
   */
  public function isUnread(): bool;

  /**
   * Возвращает метку времени создания уведомления.
   */
  public function getCreatedTime(): int;

}
