<?php

declare(strict_types=1);

namespace Drupal\astro_poll\Entity;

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
 * Сущность голоса в опросе.
 *
 * Одна строка - один выбранный вариант. У одного голосующего в одном опросе
 * одинаковые uid, voter_key и poll: для single-опроса это одна строка, для
 * multi - по строке на каждый отмеченный вариант. Анонимный голос узнаётся
 * по voter_key (случайный токен из cookie astro_poll_<nid>), запасной признак -
 * ip_hash. Сырой IP не хранится, только HMAC-хеш с солью сайта.
 *
 * Связи с другими сущностями:
 * - poll - ссылка на узел типа poll (source of truth по вариантам и датам);
 * - uid - пользователь, 0 для анонима.
 *
 * Без ревизий и без bundle. Администрирование сущности не выводится в UI:
 * голоса создаются только формой голосования, читаются сервисом
 * astro_poll.manager и выгружаются через экспорт.
 */
#[ContentEntityType(
  id: 'poll_vote',
  label: new TranslatableMarkup('Голос в опросе'),
  label_collection: new TranslatableMarkup('Голоса в опросах'),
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
  admin_permission: 'administer site configuration',
  base_table: 'astro_poll_vote',
  label_count: [
    'singular' => '@count голос',
    'plural' => '@count голосов',
  ],
)]
final class PollVote extends ContentEntityBase implements EntityOwnerInterface {

  use EntityOwnerTrait;

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);

    $fields['poll'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Опрос'))
      ->setDescription(new TranslatableMarkup('Узел типа poll, к которому относится голос.'))
      ->setSetting('target_type', 'node')
      ->setRequired(TRUE);

    $fields['uid'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Пользователь'))
      ->setDescription(new TranslatableMarkup('Автор голоса; 0 - анонимный голос.'))
      ->setSetting('target_type', 'user')
      ->setDefaultValue(0)
      ->setRequired(TRUE);

    $fields['option_index'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Вариант ответа'))
      ->setDescription(new TranslatableMarkup('Дельта варианта в field_poll_options (0, 1, 2, ...).'))
      ->setSetting('unsigned', TRUE)
      ->setDefaultValue(0)
      ->setRequired(TRUE);

    $fields['voter_key'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Ключ голосующего'))
      ->setDescription(new TranslatableMarkup('Для авторизованного - uid:<id>; для гостя - случайный токен из cookie.'))
      ->setSetting('max_length', 64)
      ->setDefaultValue('')
      ->setRequired(TRUE);

    $fields['ip_hash'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Хеш IP'))
      ->setDescription(new TranslatableMarkup('HMAC-хеш IP с солью сайта; используется только как запасная защита от повтора, если cookie недоступна.'))
      ->setSetting('max_length', 64)
      ->setDefaultValue('')
      ->setRequired(TRUE);

    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(new TranslatableMarkup('Время голосования'));

    return $fields;
  }

  /**
   * {@inheritdoc}
   */
  public function label(): string {
    return (string) new TranslatableMarkup('Голос #@id', ['@id' => $this->id() ?? '']);
  }

  /**
   * ID опроса.
   */
  public function getPollId(): int {
    return (int) ($this->get('poll')->target_id ?? 0);
  }

  /**
   * ID пользователя (0 для анонима).
   */
  public function getUserId(): int {
    return (int) ($this->get('uid')->target_id ?? 0);
  }

  /**
   * Индекс выбранного варианта.
   */
  public function getOptionIndex(): int {
    return (int) ($this->get('option_index')->value ?? 0);
  }

  /**
   * Ключ голосующего.
   */
  public function getVoterKey(): string {
    return (string) ($this->get('voter_key')->value ?? '');
  }

  /**
   * Хеш IP голосующего.
   */
  public function getIpHash(): string {
    return (string) ($this->get('ip_hash')->value ?? '');
  }

}
