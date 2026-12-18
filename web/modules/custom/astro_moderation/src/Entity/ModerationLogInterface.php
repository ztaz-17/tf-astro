<?php

declare(strict_types=1);

namespace Drupal\astro_moderation\Entity;

use Drupal\Core\Entity\ContentEntityInterface;

/**
 * Интерфейс сущности записи журнала модерации.
 */
interface ModerationLogInterface extends ContentEntityInterface {

  /**
   * Комментарий скрыт модератором.
   */
  public const ACTION_COMMENT_HIDDEN = 'comment_hidden';

  /**
   * Комментарий восстановлен модератором.
   */
  public const ACTION_COMMENT_RESTORED = 'comment_restored';

  /**
   * Жалоба на комментарий отклонена модератором.
   */
  public const ACTION_REPORT_REJECTED = 'report_rejected';

  /**
   * Тема форума скрыта модератором.
   */
  public const ACTION_FORUM_TOPIC_HIDDEN = 'forum_topic_hidden';

  /**
   * Тема форума восстановлена модератором.
   */
  public const ACTION_FORUM_TOPIC_RESTORED = 'forum_topic_restored';

  /**
   * Жалоба на тему форума отклонена модератором.
   */
  public const ACTION_FORUM_REPORT_REJECTED = 'forum_report_rejected';

  /**
   * Тема форума закреплена (пишет astro_forum).
   */
  public const ACTION_FORUM_TOPIC_PINNED = 'forum_topic_pinned';

  /**
   * Тема форума откреплена (пишет astro_forum).
   */
  public const ACTION_FORUM_TOPIC_UNPINNED = 'forum_topic_unpinned';

  /**
   * Тема форума закрыта (пишет astro_forum).
   */
  public const ACTION_FORUM_TOPIC_CLOSED = 'forum_topic_closed';

  /**
   * Тема форума открыта (пишет astro_forum).
   */
  public const ACTION_FORUM_TOPIC_OPENED = 'forum_topic_opened';

  /**
   * Тема форума перенесена (пишет astro_forum).
   */
  public const ACTION_FORUM_TOPIC_MOVED = 'forum_topic_moved';

  /**
   * Пользователь заблокирован модератором.
   */
  public const ACTION_USER_BLOCKED = 'user_blocked';

  /**
   * Работа конкурса опубликована.
   */
  public const ACTION_CONTEST_ENTRY_PUBLISHED = 'contest_entry_published';

  /**
   * Работа конкурса отклонена (скрыта).
   */
  public const ACTION_CONTEST_ENTRY_REJECTED = 'contest_entry_rejected';

  /**
   * Работа конкурса дисквалифицирована.
   */
  public const ACTION_CONTEST_ENTRY_DISQUALIFIED = 'contest_entry_disqualified';

  /**
   * Жалоба на работу конкурса отклонена.
   */
  public const ACTION_CONTEST_REPORT_REJECTED = 'contest_report_rejected';

  /**
   * Итоги конкурса опубликованы (пишет astro_contest).
   */
  public const ACTION_CONTEST_RESULTS_PUBLISHED = 'contest_results_published';

  /**
   * Голос за работу изменён (пишет astro_contest).
   */
  public const ACTION_CONTEST_VOTE_CHANGED = 'contest_vote_changed';

  /**
   * Голос за работу аннулирован (пишет astro_contest).
   */
  public const ACTION_CONTEST_VOTE_ANNULLED = 'contest_vote_annulled';

  /**
   * Человекочитаемые названия действий.
   */
  public const ACTION_LABELS = [
    self::ACTION_COMMENT_HIDDEN => 'Комментарий скрыт',
    self::ACTION_COMMENT_RESTORED => 'Комментарий восстановлен',
    self::ACTION_REPORT_REJECTED => 'Жалоба отклонена',
    self::ACTION_FORUM_TOPIC_HIDDEN => 'Тема скрыта',
    self::ACTION_FORUM_TOPIC_RESTORED => 'Тема восстановлена',
    self::ACTION_FORUM_REPORT_REJECTED => 'Жалоба на тему отклонена',
    self::ACTION_FORUM_TOPIC_PINNED => 'Тема закреплена',
    self::ACTION_FORUM_TOPIC_UNPINNED => 'Тема откреплена',
    self::ACTION_FORUM_TOPIC_CLOSED => 'Тема закрыта',
    self::ACTION_FORUM_TOPIC_OPENED => 'Тема открыта',
    self::ACTION_FORUM_TOPIC_MOVED => 'Тема перенесена',
    self::ACTION_USER_BLOCKED => 'Пользователь заблокирован',
    self::ACTION_CONTEST_ENTRY_PUBLISHED => 'Работа опубликована',
    self::ACTION_CONTEST_ENTRY_REJECTED => 'Работа отклонена',
    self::ACTION_CONTEST_ENTRY_DISQUALIFIED => 'Работа дисквалифицирована',
    self::ACTION_CONTEST_REPORT_REJECTED => 'Жалоба на работу отклонена',
    self::ACTION_CONTEST_RESULTS_PUBLISHED => 'Итоги конкурса опубликованы',
    self::ACTION_CONTEST_VOTE_CHANGED => 'Голос изменён',
    self::ACTION_CONTEST_VOTE_ANNULLED => 'Голос аннулирован',
  ];

  /**
   * Возвращает ID пользователя, совершившего действие.
   */
  public function getActorId(): int;

  /**
   * Возвращает машинное имя действия.
   */
  public function getAction(): string;

  /**
   * Возвращает человекочитаемое название действия.
   */
  public function getActionLabel(): string;

  /**
   * Возвращает тип объекта, к которому относится действие.
   */
  public function getTargetType(): string;

  /**
   * Возвращает ID объекта, к которому относится действие.
   */
  public function getTargetId(): int;

  /**
   * Возвращает причину или комментарий модератора.
   */
  public function getReason(): string;

  /**
   * Возвращает метку времени действия.
   */
  public function getCreatedTime(): int;

}
