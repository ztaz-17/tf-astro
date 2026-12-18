<?php

declare(strict_types=1);

namespace Drupal\astro_points\Entity;

use Drupal\astro_points\PointTransactionInterface;
use Drupal\astro_points\PointTransactionListBuilder;
use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\user\EntityOwnerInterface;
use Drupal\user\EntityOwnerTrait;
use Drupal\views\EntityViewsData;

/**
 * Сущность транзакции баллов.
 *
 * Хранит журнал начислений и списаний. Сумма баллов пользователя
 * в field_points — кэш, который обновляется сервисом astro_points.manager.
 */
#[ContentEntityType(
  id: 'point_transaction',
  label: new TranslatableMarkup('Транзакция баллов'),
  label_collection: new TranslatableMarkup('Транзакции баллов'),
  label_singular: new TranslatableMarkup('транзакция баллов'),
  label_plural: new TranslatableMarkup('транзакции баллов'),
  entity_keys: [
    'id' => 'id',
    'uuid' => 'uuid',
    'owner' => 'uid',
  ],
  handlers: [
    'list_builder' => PointTransactionListBuilder::class,
    'views_data' => EntityViewsData::class,
    'access' => EntityAccessControlHandler::class,
  ],
  links: [
    'collection' => '/admin/config/astro/points/transactions',
  ],
  admin_permission: 'administer astro_points',
  base_table: 'astro_points_transaction',
  label_count: [
    'singular' => '@count транзакция баллов',
    'plural' => '@count транзакций баллов',
  ],
)]
class PointTransaction extends ContentEntityBase implements PointTransactionInterface, EntityOwnerInterface {

  use EntityOwnerTrait;

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);

    $fields['uid'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Пользователь'))
      ->setDescription(new TranslatableMarkup('Пользователь, которому начислены или у которого списаны баллы.'))
      ->setSetting('target_type', 'user')
      ->setRequired(TRUE);

    $fields['action'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Действие'))
      ->setDescription(new TranslatableMarkup('Машинное имя действия, например register или comment.'))
      ->setSetting('max_length', 64)
      ->setRequired(TRUE);

    $fields['points'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Баллы'))
      ->setDescription(new TranslatableMarkup('Сколько баллов начислено (положительное число) или списано (отрицательное).'))
      ->setRequired(TRUE);

    $fields['source_entity_type'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Тип объекта-источника'))
      ->setDescription(new TranslatableMarkup('Например, node или comment.'))
      ->setSetting('max_length', 64);

    $fields['source_entity_id'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('ID объекта-источника'));

    $fields['revoked'] = BaseFieldDefinition::create('boolean')
      ->setLabel(new TranslatableMarkup('Отозвана'))
      ->setDescription(new TranslatableMarkup('Транзакция отменена: баллы списаны или начисление отозвано.'))
      ->setDefaultValue(FALSE)
      ->setRequired(TRUE);

    $fields['message'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Комментарий'))
      ->setDescription(new TranslatableMarkup('Комментарий администратора или причина отзыва.'));

    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(new TranslatableMarkup('Дата создания'));

    return $fields;
  }

  /**
   * {@inheritdoc}
   */
  public function label(): string {
    return (string) new TranslatableMarkup('Транзакция @id', ['@id' => $this->id() ?? '']);
  }

  /**
   * {@inheritdoc}
   */
  public function getUserId(): int {
    return (int) $this->getOwnerId();
  }

  /**
   * {@inheritdoc}
   */
  public function getAction(): string {
    return (string) ($this->get('action')->value ?? '');
  }

  /**
   * {@inheritdoc}
   */
  public function getPoints(): int {
    return (int) ($this->get('points')->value ?? 0);
  }

  /**
   * {@inheritdoc}
   */
  public function getSourceEntityType(): ?string {
    $value = $this->get('source_entity_type')->value;

    return $value !== NULL && $value !== '' ? (string) $value : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getSourceEntityId(): ?int {
    $value = $this->get('source_entity_id')->value;

    return $value !== NULL && $value !== '' ? (int) $value : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function isRevoked(): bool {
    return (bool) ($this->get('revoked')->value ?? FALSE);
  }

  /**
   * {@inheritdoc}
   */
  public function getMessage(): string {
    return (string) ($this->get('message')->value ?? '');
  }

  /**
   * {@inheritdoc}
   */
  public function getCreatedTime(): int {
    return (int) ($this->get('created')->value ?? 0);
  }

}
