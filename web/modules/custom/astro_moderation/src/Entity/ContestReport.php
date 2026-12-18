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
 * Сущность жалобы на работу конкурса.
 *
 * Создаётся авторизованным читателем через форму
 * /contests/work/{node}/report. Модератор рассматривает жалобу в очереди
 * /admin/community/contest-reports: скрывает работу (field_entry_status =
 * rejected), восстанавливает (published), дисквалифицирует (disqualified)
 * или отклоняет жалобу. Все решения пишутся в moderation_log.
 */
#[ContentEntityType(
  id: 'contest_report',
  label: new TranslatableMarkup('Жалоба на работу конкурса'),
  label_collection: new TranslatableMarkup('Жалобы на работы конкурса'),
  label_singular: new TranslatableMarkup('жалоба на работу конкурса'),
  label_plural: new TranslatableMarkup('жалобы на работы конкурса'),
  entity_keys: [
    'id' => 'id',
    'uuid' => 'uuid',
    'owner' => 'uid',
  ],
  handlers: [
    'access' => EntityAccessControlHandler::class,
  ],
  admin_permission: 'moderate contests',
  base_table: 'astro_moderation_contest_report',
  label_count: [
    'singular' => '@count жалоба на работу конкурса',
    'plural' => '@count жалоб на работы конкурса',
  ],
)]
class ContestReport extends ContentEntityBase implements ContestReportInterface, EntityOwnerInterface {

  use EntityOwnerTrait;

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);

    $fields['entry'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Работа конкурса'))
      ->setDescription(new TranslatableMarkup('Заявка конкурса (node:contest_entry), на которую пожаловались.'))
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
      ->setDescription(new TranslatableMarkup('Причина скрытия, восстановления, дисквалификации или отклонения жалобы.'));

    return $fields;
  }

  /**
   * {@inheritdoc}
   */
  public function label(): string {
    return (string) new TranslatableMarkup('Жалоба на работу #@id', ['@id' => $this->id() ?? '']);
  }

  /**
   * {@inheritdoc}
   */
  public function getEntry(): ?NodeInterface {
    $entry = $this->get('entry')->entity;

    return $entry instanceof NodeInterface ? $entry : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getEntryId(): ?int {
    $value = $this->get('entry')->target_id;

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
