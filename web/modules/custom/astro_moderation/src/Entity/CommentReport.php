<?php

declare(strict_types=1);

namespace Drupal\astro_moderation\Entity;

use Drupal\comment\CommentInterface;
use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\user\EntityOwnerInterface;
use Drupal\user\EntityOwnerTrait;
use Drupal\user\UserInterface;

/**
 * Сущность жалобы на комментарий.
 *
 * Жалоба создаётся авторизованным пользователем через форму
 * /comment/{comment}/report. Модератор рассматривает её в очереди
 * /admin/community/reports: скрывает комментарий, восстанавливает его
 * или отклоняет жалобу. Все решения пишутся в moderation_log.
 */
#[ContentEntityType(
  id: 'comment_report',
  label: new TranslatableMarkup('Жалоба на комментарий'),
  label_collection: new TranslatableMarkup('Жалобы на комментарии'),
  label_singular: new TranslatableMarkup('жалоба на комментарий'),
  label_plural: new TranslatableMarkup('жалобы на комментарии'),
  entity_keys: [
    'id' => 'id',
    'uuid' => 'uuid',
    'owner' => 'uid',
  ],
  handlers: [
    'access' => EntityAccessControlHandler::class,
  ],
  admin_permission: 'moderate comments',
  base_table: 'astro_moderation_report',
  label_count: [
    'singular' => '@count жалоба на комментарий',
    'plural' => '@count жалоб на комментарии',
  ],
)]
class CommentReport extends ContentEntityBase implements CommentReportInterface, EntityOwnerInterface {

  use EntityOwnerTrait;

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);

    $fields['comment'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Комментарий'))
      ->setDescription(new TranslatableMarkup('Комментарий, на который пожаловались.'))
      ->setSetting('target_type', 'comment')
      ->setRequired(TRUE);

    $fields['uid'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Заявитель'))
      ->setDescription(new TranslatableMarkup('Пользователь, отправивший жалобу.'))
      ->setSetting('target_type', 'user')
      ->setRequired(TRUE);

    $fields['reason'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Причина'))
      ->setDescription(new TranslatableMarkup('Машинный код причины из списка: spam, insult, off_topic, rules, other.'))
      ->setSetting('max_length', 64)
      ->setRequired(TRUE);

    $fields['details'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Пояснение заявителя'))
      ->setDescription(new TranslatableMarkup('Необязательный комментарий пользователя к жалобе.'));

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
    return (string) new TranslatableMarkup('Жалоба #@id', ['@id' => $this->id() ?? '']);
  }

  /**
   * {@inheritdoc}
   */
  public function getComment(): ?CommentInterface {
    $comment = $this->get('comment')->entity;

    return $comment instanceof CommentInterface ? $comment : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getCommentId(): ?int {
    $value = $this->get('comment')->target_id;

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
  public function getDetails(): string {
    return (string) ($this->get('details')->value ?? '');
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
