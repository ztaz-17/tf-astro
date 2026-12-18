<?php

declare(strict_types=1);

namespace Drupal\astro_notify;

/**
 * Управляет уведомлениями пользователей.
 */
interface NotificationManagerInterface {

  /**
   * Создаёт непрочитанное уведомление пользователя.
   *
   * @param int $uid
   *   ID получателя.
   * @param string $category
   *   Категория: system, comment, forum, contest, achievement, game.
   *   Пустая строка заменяется на system.
   * @param string $title
   *   Заголовок уведомления.
   * @param string|null $body
   *   Текст уведомления (необязательно).
   * @param string|null $link
   *   Внутренний путь для перехода, например /node/12 (необязательно).
   *
   * @return \Drupal\astro_notify\NotificationInterface
   *   Сохранённое уведомление.
   *
   * @throws \InvalidArgumentException
   *   Если получатель не найден или заголовок пуст.
   */
  public function create(int $uid, string $category, string $title, ?string $body = NULL, ?string $link = NULL): NotificationInterface;

  /**
   * Возвращает число непрочитанных уведомлений пользователя.
   */
  public function getUnreadCount(int $uid): int;

  /**
   * Отмечает уведомление прочитанным.
   *
   * Ничего не делает, если уведомление принадлежит другому пользователю
   * или уже прочитано.
   */
  public function markRead(NotificationInterface $entity, int $uid): void;

  /**
   * Отмечает все уведомления пользователя прочитанными.
   */
  public function markAllRead(int $uid): void;

}
