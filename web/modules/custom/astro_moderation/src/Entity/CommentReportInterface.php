<?php

declare(strict_types=1);

namespace Drupal\astro_moderation\Entity;

use Drupal\comment\CommentInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\user\UserInterface;

/**
 * Интерфейс сущности жалобы на комментарий.
 */
interface CommentReportInterface extends ContentEntityInterface {

  /**
   * Жалоба новая, ещё не рассмотрена.
   */
  public const STATUS_NEW = 'new';

  /**
   * Жалоба решена: комментарий скрыт (или восстановлен) модератором.
   */
  public const STATUS_RESOLVED = 'resolved';

  /**
   * Жалоба отклонена: нарушения нет, комментарий не трогали.
   */
  public const STATUS_REJECTED = 'rejected';

  /**
   * Человекочитаемые названия статусов.
   */
  public const STATUS_LABELS = [
    self::STATUS_NEW => 'Новая',
    self::STATUS_RESOLVED => 'Решена',
    self::STATUS_REJECTED => 'Отклонена',
  ];

  /**
   * Возвращает комментарий, на который пожаловались, или NULL.
   */
  public function getComment(): ?CommentInterface;

  /**
   * Возвращает ID комментария или NULL.
   */
  public function getCommentId(): ?int;

  /**
   * Возвращает ID автора жалобы.
   */
  public function getReporterId(): int;

  /**
   * Возвращает машинный код причины жалобы.
   */
  public function getReason(): string;

  /**
   * Возвращает пояснение заявителя (необязательный текст).
   */
  public function getDetails(): string;

  /**
   * Возвращает машинный статус: new, resolved или rejected.
   */
  public function getStatus(): string;

  /**
   * Возвращает человекочитаемое название статуса.
   */
  public function getStatusLabel(): string;

  /**
   * Возвращает ID модератора, рассмотревшего жалобу, или NULL.
   */
  public function getModeratorId(): ?int;

  /**
   * Возвращает пользователя-модератора или NULL.
   */
  public function getModerator(): ?UserInterface;

  /**
   * Возвращает комментарий модератора к решению.
   */
  public function getResolutionNote(): string;

  /**
   * Возвращает метку времени создания жалобы.
   */
  public function getCreatedTime(): int;

}
