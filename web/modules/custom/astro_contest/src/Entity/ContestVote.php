<?php

declare(strict_types=1);

namespace Drupal\astro_contest\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorage;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\user\EntityOwnerInterface;
use Drupal\user\EntityOwnerTrait;

/**
 * Сущность голоса за работу конкурса.
 *
 * Одна строка - один голос пользователя в одной номинации конкурса.
 * Уникальность uid+contest+nomination обеспечивается сервисом
 * astro_contest.vote_manager (проверка внутри транзакции): повторный голос
 * либо заменяет прежний при field_vote_change, либо блокируется.
 *
 * Связи:
 * - contest - узел конкурса;
 * - nomination - термин contest_nomination;
 * - entry - опубликованная работа (contest_entry);
 * - uid - пользователь-голосующий.
 *
 * Голоса создаются формой голосования, читаются сервисами и меняются
 * модератором на /admin/community/contest-votes.
 */
#[ContentEntityType(
  id: 'contest_vote',
  label: new TranslatableMarkup('Голос в конкурсе'),
  label_collection: new TranslatableMarkup('Голоса в конкурсах'),
  label_singular: new TranslatableMarkup('голос'),
  label_plural: new TranslatableMarkup('голоса'),
  entity_keys: [
    'id' => 'id',
    'uuid' => 'uuid',
    'owner' => 'uid',
  ],
  handlers: [
    'storage' => SqlContentEntityStorage::class,
    'access' => EntityAccessControlHandler::class,
  ],
  admin_permission: 'moderate contests',
  base_table: 'astro_contest_vote',
  label_count: [
    'singular' => '@count голос',
    'plural' => '@count голосов',
  ],
)]
final class ContestVote extends ContentEntityBase implements EntityOwnerInterface {

  use EntityOwnerTrait;

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);

    $fields['contest'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Конкурс'))
      ->setDescription(new TranslatableMarkup('Узел типа contest.'))
      ->setSetting('target_type', 'node')
      ->setRequired(TRUE);

    $fields['nomination'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Номинация'))
      ->setDescription(new TranslatableMarkup('Термин contest_nomination.'))
      ->setSetting('target_type', 'taxonomy_term')
      ->setRequired(TRUE);

    $fields['entry'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Работа'))
      ->setDescription(new TranslatableMarkup('Узел типа contest_entry, за который отдан голос.'))
      ->setSetting('target_type', 'node')
      ->setRequired(TRUE);

    $fields['uid'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Пользователь'))
      ->setDescription(new TranslatableMarkup('Кто проголосовал.'))
      ->setSetting('target_type', 'user')
      ->setDefaultValue(0)
      ->setRequired(TRUE);

    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(new TranslatableMarkup('Время голосования'));

    $fields['updated'] = BaseFieldDefinition::create('changed')
      ->setLabel(new TranslatableMarkup('Время изменения'));

    return $fields;
  }

  /**
   * {@inheritdoc}
   */
  public function label(): string {
    return (string) new TranslatableMarkup('Голос #@id', ['@id' => $this->id() ?? '']);
  }

  /**
   * ID конкурса.
   */
  public function getContestId(): int {
    return (int) ($this->get('contest')->target_id ?? 0);
  }

  /**
   * ID номинации.
   */
  public function getNominationId(): int {
    return (int) ($this->get('nomination')->target_id ?? 0);
  }

  /**
   * ID работы, за которую отдан голос.
   */
  public function getEntryId(): int {
    return (int) ($this->get('entry')->target_id ?? 0);
  }

  /**
   * ID пользователя-голосующего.
   */
  public function getUserId(): int {
    return (int) ($this->get('uid')->target_id ?? 0);
  }

  /**
   * Время создания голоса.
   */
  public function getCreatedTime(): int {
    return (int) ($this->get('created')->value ?? 0);
  }

  /**
   * Время последнего изменения голоса.
   */
  public function getUpdatedTime(): int {
    return (int) ($this->get('updated')->value ?? 0);
  }

  /**
   * {@inheritdoc}
   */
  public function getChangedTime(): int {
    return $this->getUpdatedTime();
  }

}
