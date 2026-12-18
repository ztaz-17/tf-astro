<?php

declare(strict_types=1);

namespace Drupal\astro_notify\Entity;

use Drupal\astro_notify\NotificationAccessControlHandler;
use Drupal\astro_notify\NotificationInterface;
use Drupal\astro_notify\NotificationListBuilder;
use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorage;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\user\EntityOwnerInterface;
use Drupal\user\EntityOwnerTrait;

/**
 * Сущность уведомления пользователя.
 *
 * Хранит уведомления центра уведомлений: получатель, категория, заголовок,
 * необязательный текст и внутренняя ссылка. Поле status — признак
 * непрочитанного: 1 = непрочитано, 0 = прочитано. Без ревизий и без bundle.
 */
#[ContentEntityType(
  id: 'notification',
  label: new TranslatableMarkup('Уведомление'),
  label_collection: new TranslatableMarkup('Уведомления'),
  label_singular: new TranslatableMarkup('уведомление'),
  label_plural: new TranslatableMarkup('уведомления'),
  entity_keys: [
    'id' => 'id',
    'uuid' => 'uuid',
    'owner' => 'uid',
    'label' => 'title',
  ],
  handlers: [
    'storage' => SqlContentEntityStorage::class,
    'list_builder' => NotificationListBuilder::class,
    'access' => NotificationAccessControlHandler::class,
  ],
  links: [
    'collection' => '/admin/content/notifications',
  ],
  admin_permission: 'administer astro_notify',
  base_table: 'astro_notify_notification',
  label_count: [
    'singular' => '@count уведомление',
    'plural' => '@count уведомлений',
  ],
)]
class Notification extends ContentEntityBase implements NotificationInterface, EntityOwnerInterface {

  use EntityOwnerTrait;

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);

    $fields['uid'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Получатель'))
      ->setDescription(new TranslatableMarkup('Пользователь, которому адресовано уведомление.'))
      ->setSetting('target_type', 'user')
      ->setRequired(TRUE);

    $fields['category'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Категория'))
      ->setDescription(new TranslatableMarkup('Машинное имя категории: system, comment, forum, contest, achievement, game.'))
      ->setSetting('max_length', 64)
      ->setDefaultValue('system')
      ->setRequired(TRUE);

    $fields['title'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Заголовок'))
      ->setDescription(new TranslatableMarkup('Краткий заголовок уведомления.'))
      ->setSetting('max_length', 255)
      ->setRequired(TRUE);

    $fields['body'] = BaseFieldDefinition::create('text_long')
      ->setLabel(new TranslatableMarkup('Текст'))
      ->setDescription(new TranslatableMarkup('Подробный текст уведомления (необязательно).'));

    $fields['link'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Ссылка'))
      ->setDescription(new TranslatableMarkup('Внутренний путь перехода, например /node/12 (необязательно).'))
      ->setSetting('max_length', 255);

    $fields['status'] = BaseFieldDefinition::create('boolean')
      ->setLabel(new TranslatableMarkup('Непрочитано'))
      ->setDescription(new TranslatableMarkup('1 — уведомление непрочитано, 0 — прочитано.'))
      ->setDefaultValue(TRUE)
      ->setRequired(TRUE);

    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(new TranslatableMarkup('Дата создания'));

    return $fields;
  }

  /**
   * {@inheritdoc}
   */
  public function label(): string {
    return $this->getTitleText();
  }

  /**
   * {@inheritdoc}
   */
  public function getCategory(): string {
    $category = $this->get('category')->value;

    return $category !== NULL && $category !== '' ? (string) $category : 'system';
  }

  /**
   * {@inheritdoc}
   */
  public function getCategoryLabel(): string {
    $category = $this->getCategory();

    return self::CATEGORY_LABELS[$category] ?? $category;
  }

  /**
   * {@inheritdoc}
   */
  public function getTitleText(): string {
    return (string) ($this->get('title')->value ?? '');
  }

  /**
   * {@inheritdoc}
   */
  public function getBodyText(): string {
    return (string) ($this->get('body')->value ?? '');
  }

  /**
   * {@inheritdoc}
   */
  public function getLinkPath(): string {
    return (string) ($this->get('link')->value ?? '');
  }

  /**
   * {@inheritdoc}
   */
  public function isUnread(): bool {
    return (bool) ($this->get('status')->value ?? FALSE);
  }

  /**
   * {@inheritdoc}
   */
  public function getCreatedTime(): int {
    return (int) ($this->get('created')->value ?? 0);
  }

}
