<?php

declare(strict_types=1);

namespace Drupal\astro_contest\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\astro_contest\Entity\JuryEvaluation;
use Drupal\node\NodeInterface;

/**
 * Оценки жюри: сохранение, выборки, нормализация и прогресс.
 *
 * Одна оценка на пару «работа + член жюри». Оценка допустима, пока конкурс
 * в priem/golosovanie (до itogi/arkhiv); комментарий обязателен.
 */
final class ContestJuryManager {

  /**
   * Конструктор сервиса.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly LoggerChannelInterface $logger,
    private readonly ContestManager $manager,
  ) {}

  /**
   * Оценка работы конкретным членом жюри.
   */
  public function evaluationFor(NodeInterface $entry, int $jurorId): ?JuryEvaluation {
    if ($jurorId <= 0) {
      return NULL;
    }
    $storage = $this->entityTypeManager->getStorage('jury_evaluation');
    try {
      $ids = $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('entry', (int) $entry->id())
        ->condition('juror', $jurorId)
        ->range(0, 1)
        ->execute();
    }
    catch (\Throwable $e) {
      return NULL;
    }
    if ($ids === []) {
      return NULL;
    }
    $evaluation = $storage->load(reset($ids));
    return $evaluation instanceof JuryEvaluation ? $evaluation : NULL;
  }

  /**
   * Все оценки работы.
   *
   * @return array<int, \Drupal\astro_contest\Entity\JuryEvaluation>
   *   Оценки; ключи - ID записей.
   */
  public function evaluationsForEntry(NodeInterface $entry): array {
    $storage = $this->entityTypeManager->getStorage('jury_evaluation');
    try {
      $ids = $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('entry', (int) $entry->id())
        ->execute();
    }
    catch (\Throwable $e) {
      return [];
    }
    if ($ids === []) {
      return [];
    }
    $evaluations = [];
    foreach ($storage->loadMultiple($ids) as $evaluation) {
      if ($evaluation instanceof JuryEvaluation) {
        $evaluations[(int) $evaluation->id()] = $evaluation;
      }
    }
    return $evaluations;
  }

  /**
   * Оценки работ конкурса одним членом жюри: entry_id => оценка.
   *
   * @param int[] $entryIds
   *   ID работ.
   *
   * @return array<int, \Drupal\astro_contest\Entity\JuryEvaluation>
   *   Оценки по работам.
   */
  public function evaluationsForJuror(array $entryIds, int $jurorId): array {
    $entryIds = array_values(array_filter(array_map('intval', $entryIds)));
    if ($entryIds === [] || $jurorId <= 0) {
      return [];
    }
    $storage = $this->entityTypeManager->getStorage('jury_evaluation');
    try {
      $ids = $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('entry', $entryIds, 'IN')
        ->condition('juror', $jurorId)
        ->execute();
    }
    catch (\Throwable $e) {
      return [];
    }
    if ($ids === []) {
      return [];
    }
    $evaluations = [];
    foreach ($storage->loadMultiple($ids) as $evaluation) {
      if ($evaluation instanceof JuryEvaluation) {
        $evaluations[$evaluation->getEntryId()] = $evaluation;
      }
    }
    return $evaluations;
  }

  /**
   * Сохраняет (или обновляет) оценку жюри.
   *
   * @param array<int, int|string> $scores
   *   Баллы по индексам критериев.
   * @param string $comment
   *   Комментарий жюри.
   *
   * @throws \InvalidArgumentException
   *   Если баллы или комментарий неверны.
   * @throws \RuntimeException
   *   Если оценивать уже нельзя или работа не относится к конкурсу.
   */
  public function saveEvaluation(NodeInterface $contest, NodeInterface $entry, int $jurorId, array $scores, string $comment): JuryEvaluation {
    if ($jurorId <= 0) {
      throw new \RuntimeException('Не удалось определить члена жюри.');
    }
    if (!$this->manager->juryOpen($contest)) {
      throw new \RuntimeException('Итоги подведены: оценка доступна только для просмотра.');
    }
    if ((int) ($entry->get('field_contest')->target_id ?? 0) !== (int) $contest->id()) {
      throw new \RuntimeException('Работа относится к другому конкурсу.');
    }
    if ($this->manager->entryStatus($entry) !== 'published' || !$entry->isPublished()) {
      throw new \RuntimeException('Оценивать можно только опубликованные работы.');
    }

    $criteria = $this->manager->criteria($contest);
    if ($criteria === []) {
      throw new \RuntimeException('Для конкурса не заданы критерии оценки.');
    }

    $cleanScores = [];
    $total = 0;
    foreach ($criteria as $criterion) {
      $index = (int) $criterion['index'];
      $max = (int) $criterion['max'];
      $raw = $scores[$index] ?? $scores[(string) $index] ?? NULL;
      if ($raw === NULL || $raw === '' || !is_numeric($raw)) {
        throw new \InvalidArgumentException('Поставьте оценку по каждому критерию.');
      }
      $value = (int) $raw;
      if ((string) (int) $raw !== trim((string) $raw) && !is_int($raw)) {
        // Дробные баллы не принимаем.
        throw new \InvalidArgumentException('Баллы должны быть целыми числами.');
      }
      if ($value < 0 || $value > $max) {
        throw new \InvalidArgumentException(sprintf('Балл по критерию «%s» должен быть от 0 до %d.', $criterion['title'], $max));
      }
      $cleanScores[$index] = $value;
      $total += $value;
    }

    $comment = trim($comment);
    if ($comment === '') {
      throw new \InvalidArgumentException('Напишите комментарий к оценке: без него оценка не сохраняется.');
    }
    if (mb_strlen($comment, 'UTF-8') > 5000) {
      throw new \InvalidArgumentException('Комментарий слишком длинный: не больше 5000 знаков.');
    }

    $storage = $this->entityTypeManager->getStorage('jury_evaluation');
    $now = time();
    $existing = $this->evaluationFor($entry, $jurorId);
    $values = [
      'contest' => ['target_id' => (int) $contest->id()],
      'entry' => ['target_id' => (int) $entry->id()],
      'juror' => ['target_id' => $jurorId],
      'scores' => json_encode($cleanScores, JSON_UNESCAPED_UNICODE),
      'comment' => ['value' => $comment, 'format' => 'filtered_html'],
      'total' => $total,
      'updated' => $now,
    ];

    try {
      if ($existing !== NULL) {
        foreach ($values as $field => $value) {
          $existing->set($field, $value);
        }
        $existing->save();
        return $existing;
      }
      $evaluation = $storage->create($values + ['created' => $now]);
      $evaluation->save();
      return $evaluation;
    }
    catch (\Throwable $e) {
      $this->logger->error('Не удалось сохранить оценку жюри @uid за работу @entry: @message', [
        '@uid' => $jurorId,
        '@entry' => $entry->id(),
        '@message' => $e->getMessage(),
      ]);
      throw new \RuntimeException('Не удалось сохранить оценку. Попробуйте ещё раз.');
    }
  }

  /**
   * Нормализованный балл одной оценки (0..100).
   *
   * @param array<int, array{index: int, title: string, max: int}> $criteria
   *   Критерии конкурса.
   */
  public function normalizedScore(JuryEvaluation $evaluation, array $criteria): float {
    $maxTotal = $this->manager->criteriaMaxTotal($criteria);
    if ($maxTotal <= 0) {
      return 0.0;
    }
    $score = ($evaluation->getTotal() / $maxTotal) * 100;
    return max(0.0, min(100.0, $score));
  }

  /**
   * Сводка оценок работы жюри.
   *
   * @param array<int, array{index: int, title: string, max: int}> $criteria
   *   Критерии конкурса.
   *
   * @return array{count: int, average: float|null, normalized: float}
   *   Число оценок, средний сырой балл и средний нормализованный балл (0..100).
   */
  public function entryJuryStats(NodeInterface $entry, array $criteria): array {
    $evaluations = $this->evaluationsForEntry($entry);
    if ($evaluations === []) {
      return ['count' => 0, 'average' => NULL, 'normalized' => 0.0];
    }
    $sum = 0.0;
    foreach ($evaluations as $evaluation) {
      $sum += $this->normalizedScore($evaluation, $criteria);
    }
    $count = count($evaluations);
    return [
      'count' => $count,
      'average' => $sum / $count,
      'normalized' => $sum / $count,
    ];
  }

  /**
   * Прогресс жюри по опубликованным работам конкурса.
   *
   * @param \Drupal\node\NodeInterface[] $entries
   *   Опубликованные работы.
   *
   * @return array{total: int, evaluated: int, percent: int}
   *   Прогресс.
   */
  public function progressForJury(array $entries, int $jurorId): array {
    $entryIds = [];
    foreach ($entries as $entry) {
      if ($entry instanceof NodeInterface) {
        $entryIds[] = (int) $entry->id();
      }
    }
    $evaluations = $this->evaluationsForJuror($entryIds, $jurorId);
    $total = count($entryIds);
    $evaluated = count($evaluations);
    return [
      'total' => $total,
      'evaluated' => $evaluated,
      'percent' => $total > 0 ? (int) round($evaluated / $total * 100) : 0,
    ];
  }

}
