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

/**
 * Сущность оценки жюри за работу конкурса.
 *
 * Одна строка - оценка одного члена жюри за одну работу: баллы по критериям
 * (JSON вида {"0":8,"1":9,"2":7}), сумма баллов, комментарий. Уникальность
 * entry+juror обеспечивает сервис astro_contest.jury_manager.
 */
#[ContentEntityType(
  id: 'jury_evaluation',
  label: new TranslatableMarkup('Оценка жюри'),
  label_collection: new TranslatableMarkup('Оценки жюри'),
  label_singular: new TranslatableMarkup('оценка жюри'),
  label_plural: new TranslatableMarkup('оценки жюри'),
  entity_keys: [
    'id' => 'id',
    'uuid' => 'uuid',
  ],
  handlers: [
    'storage' => SqlContentEntityStorage::class,
    'access' => EntityAccessControlHandler::class,
  ],
  admin_permission: 'jury score',
  base_table: 'astro_contest_jury_evaluation',
  label_count: [
    'singular' => '@count оценка жюри',
    'plural' => '@count оценок жюри',
  ],
)]
final class JuryEvaluation extends ContentEntityBase {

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

    $fields['entry'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Работа'))
      ->setDescription(new TranslatableMarkup('Узел типа contest_entry.'))
      ->setSetting('target_type', 'node')
      ->setRequired(TRUE);

    $fields['juror'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Член жюри'))
      ->setDescription(new TranslatableMarkup('Пользователь, выставивший оценку.'))
      ->setSetting('target_type', 'user')
      ->setRequired(TRUE);

    $fields['scores'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Баллы по критериям'))
      ->setDescription(new TranslatableMarkup('JSON вида {"0": 8, "1": 9}: индекс критерия - балл.'));

    $fields['comment'] = BaseFieldDefinition::create('text_long')
      ->setLabel(new TranslatableMarkup('Комментарий жюри'))
      ->setDescription(new TranslatableMarkup('Обоснование оценки. Обязателен при сохранении.'));

    $fields['total'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Сумма баллов'))
      ->setDescription(new TranslatableMarkup('Сумма баллов по всем критериям (сырое значение, без нормализации).'))
      ->setSetting('unsigned', TRUE)
      ->setDefaultValue(0)
      ->setRequired(TRUE);

    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(new TranslatableMarkup('Время создания'));

    $fields['updated'] = BaseFieldDefinition::create('changed')
      ->setLabel(new TranslatableMarkup('Время изменения'));

    return $fields;
  }

  /**
   * {@inheritdoc}
   */
  public function label(): string {
    return (string) new TranslatableMarkup('Оценка #@id', ['@id' => $this->id() ?? '']);
  }

  /**
   * ID конкурса.
   */
  public function getContestId(): int {
    return (int) ($this->get('contest')->target_id ?? 0);
  }

  /**
   * ID работы.
   */
  public function getEntryId(): int {
    return (int) ($this->get('entry')->target_id ?? 0);
  }

  /**
   * ID члена жюри.
   */
  public function getJurorId(): int {
    return (int) ($this->get('juror')->target_id ?? 0);
  }

  /**
   * Сырые баллы по критериям: индекс => число.
   *
   * @return array<int, int>
   *   Баллы.
   */
  public function getScores(): array {
    $raw = (string) ($this->get('scores')->value ?? '');
    if ($raw === '') {
      return [];
    }
    $decoded = json_decode($raw, TRUE);
    if (!is_array($decoded)) {
      return [];
    }
    $scores = [];
    foreach ($decoded as $index => $score) {
      if (is_numeric($index) && is_numeric($score)) {
        $scores[(int) $index] = (int) $score;
      }
    }
    ksort($scores);
    return $scores;
  }

  /**
   * Комментарий жюри.
   */
  public function getComment(): string {
    return (string) ($this->get('comment')->value ?? '');
  }

  /**
   * Сумма баллов.
   */
  public function getTotal(): int {
    return (int) ($this->get('total')->value ?? 0);
  }

  /**
   * Время последнего изменения.
   */
  public function getUpdatedTime(): int {
    return (int) ($this->get('updated')->value ?? 0);
  }

}
