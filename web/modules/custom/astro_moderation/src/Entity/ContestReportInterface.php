<?php

declare(strict_types=1);

namespace Drupal\astro_moderation\Entity;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;

/**
 * Интерфейс сущности жалобы на работу конкурса.
 */
interface ContestReportInterface extends ContentEntityInterface {

  /**
   * Жалоба новая, ещё не рассмотрена.
   */
  public const STATUS_NEW = 'new';

  /**
   * Жалоба решена: работа отклонена, восстановлена или дисквалифицирована.
   */
  public const STATUS_RESOLVED = 'resolved';

  /**
   * Жалоба отклонена: нарушения нет, работа не менялась.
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
   * Возвращает работу, на которую пожаловались, или NULL.
   */
  public function getEntry(): ?NodeInterface;

  /**
   * Возвращает ID работы или NULL.
   */
  public function getEntryId(): ?int;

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
  public function getNote(): string;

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
