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
 * Реакция пользователя на комментарий.
 *
 * Сейчас поддерживается один тип реакции - like. Уникальность
 * (comment, uid, type) обеспечивается проверкой в сервисе и уникальным
 * индексом в таблице.
 */
#[ContentEntityType(
  id: 'comment_reaction',
  label: new TranslatableMarkup('Реакция на комментарий'),
  label_collection: new TranslatableMarkup('Реакции на комментарии'),
  label_singular: new TranslatableMarkup('реакция на комментарий'),
  label_plural: new TranslatableMarkup('реакции на комментарии'),
  entity_keys: [
    'id' => 'id',
    'uuid' => 'uuid',
    'owner' => 'uid',
  ],
  handlers: [
    'storage' => \Drupal\Core\Entity\Sql\SqlContentEntityStorage::class,
  ],
  admin_permission: 'administer comments',
  base_table: 'astro_community_reaction',
  label_count: [
    'singular' => '@count реакция',
    'plural' => '@count реакций',
  ],
)]
class CommentReaction extends ContentEntityBase implements EntityOwnerInterface {

  use EntityOwnerTrait;

  /**
   * Тип реакции «нравится».
   */
  public const TYPE_LIKE = 'like';

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);

    $fields['comment'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Комментарий'))
      ->setDescription(new TranslatableMarkup('Комментарий, к которому относится реакция.'))
      ->setSetting('target_type', 'comment')
      ->setRequired(TRUE);

    $fields['uid'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Пользователь'))
      ->setDescription(new TranslatableMarkup('Пользователь, поставивший реакцию.'))
      ->setSetting('target_type', 'user')
      ->setRequired(TRUE);

    $fields['type'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Тип реакции'))
      ->setDescription(new TranslatableMarkup('Машинное имя типа реакции, сейчас только like.'))
      ->setSetting('max_length', 32)
      ->setDefaultValue(self::TYPE_LIKE)
      ->setRequired(TRUE);

    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(new TranslatableMarkup('Дата создания'));

    return $fields;
  }

  /**
   * {@inheritdoc}
   */
  public function label(): string {
    return (string) new TranslatableMarkup('Реакция @id', ['@id' => $this->id() ?? '']);
  }

  /**
   * ID комментария.
   */
  public function getCommentId(): int {
    return (int) ($this->get('comment')->target_id ?? 0);
  }

  /**
   * Тип реакции.
   */
  public function getReactionType(): string {
    $type = (string) ($this->get('type')->value ?? '');

    return $type !== '' ? $type : self::TYPE_LIKE;
  }

  /**
   * Время создания реакции.
   */
  public function getCreatedTime(): int {
    return (int) ($this->get('created')->value ?? 0);
  }

}
