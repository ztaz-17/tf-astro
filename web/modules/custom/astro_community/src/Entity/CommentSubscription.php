<?php

declare(strict_types=1);

namespace Drupal\astro_community\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\user\EntityOwnerInterface;
use Drupal\user\EntityOwnerTrait;

/**
 * Подписка пользователя на обсуждение материала.
 *
 * Уникальность пары (uid, nid) обеспечивается проверкой в сервисе и
 * уникальным индексом в таблице.
 */
#[ContentEntityType(
  id: 'comment_subscription',
  label: new TranslatableMarkup('Подписка на обсуждение'),
  label_collection: new TranslatableMarkup('Подписки на обсуждения'),
  label_singular: new TranslatableMarkup('подписка на обсуждение'),
  label_plural: new TranslatableMarkup('подписки на обсуждения'),
  entity_keys: [
    'id' => 'id',
    'uuid' => 'uuid',
    'owner' => 'uid',
  ],
  handlers: [
    'storage' => \Drupal\Core\Entity\Sql\SqlContentEntityStorage::class,
  ],
  admin_permission: 'administer comments',
  base_table: 'astro_community_subscription',
  label_count: [
    'singular' => '@count подписка',
    'plural' => '@count подписок',
  ],
)]
class CommentSubscription extends ContentEntityBase implements EntityOwnerInterface {

  use EntityOwnerTrait;

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);

    $fields['uid'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Пользователь'))
      ->setDescription(new TranslatableMarkup('Подписчик.'))
      ->setSetting('target_type', 'user')
      ->setRequired(TRUE);

    $fields['nid'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Материал'))
      ->setDescription(new TranslatableMarkup('Материал, обсуждение которого отслеживается.'))
      ->setSetting('target_type', 'node')
      ->setRequired(TRUE);

    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(new TranslatableMarkup('Дата создания'));

    return $fields;
  }

  /**
   * {@inheritdoc}
   */
  public function label(): string {
    return (string) new TranslatableMarkup('Подписка @id', ['@id' => $this->id() ?? '']);
  }

  /**
   * ID материала.
   */
  public function getNodeId(): int {
    return (int) ($this->get('nid')->target_id ?? 0);
  }

  /**
   * Время создания подписки.
   */
  public function getCreatedTime(): int {
    return (int) ($this->get('created')->value ?? 0);
  }

}
