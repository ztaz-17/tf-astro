<?php

declare(strict_types=1);

namespace Drupal\astro_points;

use Drupal\Core\Entity\ContentEntityInterface;

/**
 * Интерфейс сущности транзакции баллов.
 */
interface PointTransactionInterface extends ContentEntityInterface {

  /**
   * Возвращает ID пользователя, которому принадлежит транзакция.
   */
  public function getUserId(): int;

  /**
   * Возвращает машинное имя действия.
   */
  public function getAction(): string;

  /**
   * Возвращает количество баллов: положительное — начисление, отрицательное — списание.
   */
  public function getPoints(): int;

  /**
   * Возвращает тип объекта-источника или NULL.
   */
  public function getSourceEntityType(): ?string;

  /**
   * Возвращает ID объекта-источника или NULL.
   */
  public function getSourceEntityId(): ?int;

  /**
   * Отозвана ли транзакция.
   */
  public function isRevoked(): bool;

  /**
   * Возвращает комментарий администратора или причину отзыва.
   */
  public function getMessage(): string;

  /**
   * Возвращает метку времени создания транзакции.
   */
  public function getCreatedTime(): int;

}
