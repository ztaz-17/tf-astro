<?php

declare(strict_types=1);

namespace Drupal\astro_moderation\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\user\EntityOwnerInterface;
use Drupal\user\EntityOwnerTrait;

/**
 * Сущность записи журнала модерации.
 *
 * Каждое действие модератора (скрытие комментария, восстановление,
 * отклонение жалобы) оставляет запись: кто, что, над каким объектом,
 * почему и когда. Записи только добавляются; журнал смотрит страница
 * /admin/community/moderation-log.
 */
#[ContentEntityType(
  id: 'moderation_log',
  label: new TranslatableMarkup('Запись журнала модерации'),
  label_collection: new TranslatableMarkup('Журнал модерации'),
  label_singular: new TranslatableMarkup('запись журнала модерации'),
  label_plural: new TranslatableMarkup('записи журнала модерации'),
  entity_keys: [
    'id' => 'id',
    'uuid' => 'uuid',
    'owner' => 'uid',
  ],
  handlers: [
    'access' => EntityAccessControlHandler::class,
  ],
  admin_permission: 'moderate comments',
  base_table: 'astro_moderation_log',
  label_count: [
    'singular' => '@count запись журнала модерации',
    'plural' => '@count записей журнала модерации',
  ],
)]
class ModerationLog extends ContentEntityBase implements ModerationLogInterface, EntityOwnerInterface {

  use EntityOwnerTrait;

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);

    $fields['uid'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Модератор'))
      ->setDescription(new TranslatableMarkup('Пользователь, совершивший действие.'))
      ->setSetting('target_type', 'user')
      ->setRequired(TRUE);

    $fields['action'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Действие'))
      ->setDescription(new TranslatableMarkup('Машинное имя действия: comment_hidden, comment_restored, report_rejected.'))
      ->setSetting('max_length', 64)
      ->setRequired(TRUE);

    $fields['target_type'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Тип объекта'))
      ->setDescription(new TranslatableMarkup('Например, comment или comment_report.'))
      ->setSetting('max_length', 64)
      ->setRequired(TRUE);

    $fields['target_id'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('ID объекта'))
      ->setRequired(TRUE);

    $fields['reason'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Причина'))
      ->setDescription(new TranslatableMarkup('Причина скрытия или восстановления, комментарий к отклонению жалобы.'));

    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(new TranslatableMarkup('Дата создания'));

    return $fields;
  }

  /**
   * {@inheritdoc}
   */
  public function label(): string {
    return (string) new TranslatableMarkup('Запись журнала #@id', ['@id' => $this->id() ?? '']);
  }

  /**
   * {@inheritdoc}
   */
  public function getActorId(): int {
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
  public function getActionLabel(): string {
    $action = $this->getAction();

    return self::ACTION_LABELS[$action] ?? $action;
  }

  /**
   * {@inheritdoc}
   */
  public function getTargetType(): string {
    return (string) ($this->get('target_type')->value ?? '');
  }

  /**
   * {@inheritdoc}
   */
  public function getTargetId(): int {
    return (int) ($this->get('target_id')->value ?? 0);
  }

  /**
   * {@inheritdoc}
   */
  public function getReason(): string {
    return (string) ($this->get('reason')->value ?? '');
  }

  /**
   * {@inheritdoc}
   */
  public function getCreatedTime(): int {
    return (int) ($this->get('created')->value ?? 0);
  }

}
