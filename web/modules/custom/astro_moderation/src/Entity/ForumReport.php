<?php

declare(strict_types=1);

namespace Drupal\astro_moderation\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\node\NodeInterface;
use Drupal\user\EntityOwnerInterface;
use Drupal\user\EntityOwnerTrait;
use Drupal\user\UserInterface;

/**
 * Сущность жалобы на тему форума.
 *
 * Создаётся авторизованным читателем через форму /forum/topic/{node}/report.
 * Модератор рассматривает жалобу в очереди /admin/community/forum-reports:
 * скрывает тему (unpublish), восстанавливает (publish) или отклоняет жалобу.
 * Все решения пишутся в moderation_log.
 */
#[ContentEntityType(
  id: 'forum_report',
  label: new TranslatableMarkup('Жалоба на тему форума'),
  label_collection: new TranslatableMarkup('Жалобы на темы форума'),
  label_singular: new TranslatableMarkup('жалоба на тему форума'),
  label_plural: new TranslatableMarkup('жалобы на темы форума'),
  entity_keys: [
    'id' => 'id',
    'uuid' => 'uuid',
    'owner' => 'uid',
  ],
  handlers: [
    'access' => EntityAccessControlHandler::class,
  ],
  admin_permission: 'moderate forum',
  base_table: 'astro_moderation_forum_report',
  label_count: [
    'singular' => '@count жалоба на тему форума',
    'plural' => '@count жалоб на темы форума',
  ],
)]
class ForumReport extends ContentEntityBase implements ForumReportInterface, EntityOwnerInterface {

  use EntityOwnerTrait;

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);

    $fields['node'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Тема форума'))
      ->setDescription(new TranslatableMarkup('Тема форума (node:forum_topic), на которую пожаловались.'))
      ->setSetting('target_type', 'node')
      ->setRequired(TRUE);

    $fields['uid'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Заявитель'))
      ->setDescription(new TranslatableMarkup('Пользователь, отправивший жалобу.'))
      ->setSetting('target_type', 'user')
      ->setRequired(TRUE);

    $fields['reason'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Причина'))
      ->setDescription(new TranslatableMarkup('Машинный код причины из списка: spam, abuse, hate, personal_data, illegal, off_topic, other.'))
      ->setSetting('max_length', 64)
      ->setRequired(TRUE);

    $fields['note'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Пояснение заявителя'))
      ->setDescription(new TranslatableMarkup('Необязательный комментарий пользователя к жалобе; для причины «Другое» обязателен.'));

    $fields['status'] = BaseFieldDefinition::create('list_string')
      ->setLabel(new TranslatableMarkup('Статус'))
      ->setDescription(new TranslatableMarkup('new — жалоба ждёт решения, resolved — решена, rejected — отклонена.'))
      ->setSetting('allowed_values', self::STATUS_LABELS)
      ->setDefaultValue(self::STATUS_NEW)
      ->setRequired(TRUE);

    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(new TranslatableMarkup('Дата создания'));

    $fields['moderator'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Модератор'))
      ->setDescription(new TranslatableMarkup('Пользователь, рассмотревший жалобу.'))
      ->setSetting('target_type', 'user');

    $fields['resolution_note'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Решение модератора'))
      ->setDescription(new TranslatableMarkup('Причина скрытия, восстановления или отклонения жалобы.'));

    return $fields;
  }

  /**
   * {@inheritdoc}
   */
  public function label(): string {
    return (string) new TranslatableMarkup('Жалоба на тему #@id', ['@id' => $this->id() ?? '']);
  }

  /**
   * {@inheritdoc}
   */
  public function getTopic(): ?NodeInterface {
    $node = $this->get('node')->entity;

    return $node instanceof NodeInterface ? $node : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getTopicId(): ?int {
    $value = $this->get('node')->target_id;

    return $value !== NULL && $value !== '' ? (int) $value : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getReporterId(): int {
    return (int) $this->getOwnerId();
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
  public function getNote(): string {
    return (string) ($this->get('note')->value ?? '');
  }

  /**
   * {@inheritdoc}
   */
  public function getStatus(): string {
    $status = (string) ($this->get('status')->value ?? '');

    return $status !== '' ? $status : self::STATUS_NEW;
  }

  /**
   * {@inheritdoc}
   */
  public function getStatusLabel(): string {
    $status = $this->getStatus();

    return self::STATUS_LABELS[$status] ?? $status;
  }

  /**
   * {@inheritdoc}
   */
  public function getModeratorId(): ?int {
    $value = $this->get('moderator')->target_id;

    return $value !== NULL && $value !== '' ? (int) $value : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getModerator(): ?UserInterface {
    $moderator = $this->get('moderator')->entity;

    return $moderator instanceof UserInterface ? $moderator : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getResolutionNote(): string {
    return (string) ($this->get('resolution_note')->value ?? '');
  }

  /**
   * {@inheritdoc}
   */
  public function getCreatedTime(): int {
    return (int) ($this->get('created')->value ?? 0);
  }

}
