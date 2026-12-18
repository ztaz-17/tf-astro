<?php

declare(strict_types=1);

namespace Drupal\astro_contest\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\node\NodeInterface;

/**
 * Расчёт итогов конкурса по модели оценки.
 *
 * По каждой номинации берутся published-работы (дисквалифицированные и
 * отклонённые не попадают), считаются голоса и средний нормализованный балл
 * жюри (0..100). Модели:
 * - zhuri - балл жюри;
 * - golosovanie - публичные голоса (нормализованные 0..100 от максимума);
 * - smeshannaya - jury_weight * балл жюри + vote_weight * голоса,
 *   нормируется на сумму весов.
 * Победители - топ-3 в номинации с баллом > 0. Спецноминации выводятся
 * отдельно.
 */
final class ContestResults {

  /**
   * Конструктор сервиса.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ContestManager $manager,
    private readonly ContestVoteManager $voteManager,
    private readonly ContestJuryManager $juryManager,
    private readonly LoggerChannelInterface $logger,
  ) {}

  /**
   * Считает итоги конкурса.
   *
   * @return array<string, mixed>
   *   Модель, веса, группы по номинациям, спецноминации и счётчики.
   */
  public function compute(NodeInterface $contest): array {
    $status = $this->manager->contestStatus($contest);
    $model = $this->manager->contestModel($contest);
    $model = $model !== '' ? $model : 'zhuri';
    $settings = $this->manager->settings();
    $juryWeight = (int) $settings['jury_weight'];
    $voteWeight = (int) $settings['vote_weight'];
    $weightSum = $juryWeight + $voteWeight;
    if ($weightSum <= 0) {
      $juryWeight = 60;
      $voteWeight = 40;
      $weightSum = 100;
    }

    $criteria = $this->manager->criteria($contest);
    $entries = $this->manager->publishedEntries($contest);
    $publishedEntryIds = [];
    foreach ($entries as $entry) {
      $publishedEntryIds[(int) $entry->id()] = TRUE;
    }

    // Голоса только за опубликованные работы конкурса.
    $voteCounts = [];
    foreach ($this->voteManager->loadContestVotes((int) $contest->id()) as $vote) {
      $entryId = $vote->getEntryId();
      if (isset($publishedEntryIds[$entryId])) {
        $voteCounts[$entryId] = ($voteCounts[$entryId] ?? 0) + 1;
      }
    }

    // Группы по номинациям: сначала номинации конкурса, затем прочие,
    // встретившиеся у работ.
    $nominationOrder = [];
    $nominationNames = [];
    foreach ($this->manager->contestNominations($contest) as $tid => $term) {
      $nominationOrder[] = (int) $tid;
      $nominationNames[(int) $tid] = (string) $term->label();
    }
    $entriesByNomination = [];
    foreach ($entries as $entry) {
      $tid = (int) ($entry->get('field_nomination')->target_id ?? 0);
      if (!in_array($tid, $nominationOrder, TRUE)) {
        $nominationOrder[] = $tid;
        $nominationNames[$tid] = $tid > 0 ? $this->manager->termName($tid) : 'Без номинации';
      }
      $entriesByNomination[$tid][] = $entry;
    }

    $groups = [];
    $totalVotes = 0;
    $authors = [];
    foreach ($nominationOrder as $tid) {
      $groupEntries = $entriesByNomination[$tid] ?? [];
      if ($groupEntries === [] && $nominationOrder === [] ) {
        continue;
      }

      $maxVotes = 0;
      foreach ($groupEntries as $entry) {
        $maxVotes = max($maxVotes, $voteCounts[(int) $entry->id()] ?? 0);
      }

      $rows = [];
      foreach ($groupEntries as $entry) {
        $entryId = (int) $entry->id();
        $votes = (int) ($voteCounts[$entryId] ?? 0);
        $totalVotes += $votes;
        $authorId = $this->manager->entryAuthorId($entry);
        $author = $this->manager->entryAuthor($entry);
        if ($authorId > 0) {
          $authors[$authorId] = TRUE;
        }
        $juryStats = $this->juryManager->entryJuryStats($entry, $criteria);
        $juryScore = $juryStats['count'] > 0 ? (float) $juryStats['normalized'] : 0.0;
        $hasJury = $juryStats['count'] > 0;
        $voteNorm = $maxVotes > 0 ? ($votes / $maxVotes) * 100 : 0.0;

        $hasScore = FALSE;
        switch ($model) {
          case 'golosovanie':
            $score = $voteNorm;
            $hasScore = $votes > 0;
            break;

          case 'smeshannaya':
            $score = ($juryWeight * $juryScore + $voteWeight * $voteNorm) / $weightSum;
            $hasScore = $hasJury || $votes > 0;
            break;

          default:
            $score = $juryScore;
            $hasScore = $hasJury;
            break;
        }
        $score = round($score, 2);

        $special = $entry->hasField('field_special_nomination')
          ? trim((string) ($entry->get('field_special_nomination')->value ?? ''))
          : '';
        $ageId = (int) ($entry->get('field_age_category')->target_id ?? 0);

        $rows[] = [
          'entry_id' => $entryId,
          'title' => (string) $entry->label(),
          'url' => $this->manager->entryUrl($entry),
          'author' => $author ? [
            'id' => $authorId,
            'name' => (string) $author->getDisplayName(),
            'url' => $this->manager->userUrl($authorId),
          ] : ['id' => $authorId, 'name' => 'Участник', 'url' => ''],
          'nomination_id' => $tid,
          'age_name' => $ageId > 0 ? $this->manager->termName($ageId) : '',
          'special' => $special,
          'votes' => $votes,
          'jury_count' => (int) $juryStats['count'],
          'jury_score' => round($juryScore, 2),
          'jury_score_label' => $this->formatScore($juryScore),
          'vote_norm' => round($voteNorm, 2),
          'score' => $score,
          'score_label' => $this->formatScore($score),
          'has_score' => $hasScore,
          'place' => NULL,
          'in_top3' => FALSE,
        ];
      }

      usort($rows, static function (array $a, array $b): int {
        if ($a['score'] !== $b['score']) {
          return $b['score'] <=> $a['score'];
        }
        if ($a['votes'] !== $b['votes']) {
          return $b['votes'] <=> $a['votes'];
        }
        if ($a['jury_score'] !== $b['jury_score']) {
          return $b['jury_score'] <=> $a['jury_score'];
        }
        return strcmp(mb_strtolower($a['title'], 'UTF-8'), mb_strtolower($b['title'], 'UTF-8'));
      });

      $winners = [];
      $place = 0;
      foreach ($rows as &$row) {
        if ($row['has_score'] && $row['score'] > 0) {
          $place++;
          $row['place'] = $place;
          $row['in_top3'] = $place <= 3;
          if ($place <= 3) {
            $winners[] = $row;
          }
        }
      }
      unset($row);

      if ($groupEntries === []) {
        $emptyText = 'В этой номинации пока нет работ.';
      }
      elseif ($winners === []) {
        $emptyText = $model === 'zhuri'
          ? 'Жюри ещё не оценило работы.'
          : ($model === 'golosovanie' ? 'Пока нет голосов за работы.' : 'Жюри ещё не оценило работы, голосов пока нет.');
      }
      else {
        $emptyText = '';
      }

      $groups[] = [
        'tid' => $tid,
        'name' => $nominationNames[$tid] ?? 'Без номинации',
        'winners' => $winners,
        'entries' => $rows,
        'entry_count' => count($groupEntries),
        'votes_count' => array_sum(array_column($rows, 'votes')),
        'empty_text' => $emptyText,
        'has_winners' => $winners !== [],
      ];
    }

    // Специальные номинации: заполняет модератор/редактор в поле работы.
    $specials = [];
    foreach ($entries as $entry) {
      $special = $entry->hasField('field_special_nomination')
        ? trim((string) ($entry->get('field_special_nomination')->value ?? ''))
        : '';
      if ($special === '') {
        continue;
      }
      $entryId = (int) $entry->id();
      $authorId = $this->manager->entryAuthorId($entry);
      $author = $this->manager->entryAuthor($entry);
      $nominationId = (int) ($entry->get('field_nomination')->target_id ?? 0);
      $specials[] = [
        'entry_id' => $entryId,
        'title' => (string) $entry->label(),
        'url' => $this->manager->entryUrl($entry),
        'special' => $special,
        'nomination_id' => $nominationId,
        'nomination' => $this->manager->termName($nominationId),
        'author' => $author ? [
          'id' => $authorId,
          'name' => (string) $author->getDisplayName(),
          'url' => $this->manager->userUrl($authorId),
        ] : ['id' => $authorId, 'name' => 'Участник', 'url' => ''],
      ];
    }

    $hasWinners = FALSE;
    foreach ($groups as $group) {
      if ($group['winners'] !== []) {
        $hasWinners = TRUE;
        break;
      }
    }

    return [
      'model' => $model,
      'model_label' => $this->manager->modelLabel($model),
      'weights' => [
        'jury' => $juryWeight,
        'vote' => $voteWeight,
      ],
      'result_date' => ($date = $this->manager->dateValue($contest, 'field_results_date')) !== NULL
        ? $this->manager->formatTimestamp($date)
        : '',
      'status' => $status,
      'is_published' => in_array($status, ['itogi', 'arkhiv'], TRUE),
      'groups' => $groups,
      'specials' => $specials,
      'has_entries' => $entries !== [],
      'has_winners' => $hasWinners,
      'has_specials' => $specials !== [],
      'entries_count' => count($entries),
      'participants_count' => count($authors),
      'votes_total' => $totalVotes,
    ];
  }

  /**
   * Результат конкретной работы в итогах.
   *
   * @param array<string, mixed>|null $results
   *   Заранее посчитанные итоги конкурса (необязательно).
   *
   * @return array<string, mixed>
   *   Место, балл, голоса и флаг попадания в топ-3.
   */
  public function entryResult(NodeInterface $contest, NodeInterface $entry, ?array $results = NULL): array {
    $results ??= $this->compute($contest);
    $entryId = (int) $entry->id();
    $empty = [
      'has_result' => FALSE,
      'place' => NULL,
      'in_top3' => FALSE,
      'score' => 0.0,
      'score_label' => '0',
      'votes' => 0,
      'jury_score' => 0.0,
      'jury_score_label' => '0',
      'jury_count' => 0,
      'group_name' => '',
      'group_tid' => 0,
      'entries_in_group' => 0,
      'special' => '',
    ];
    foreach ($results['groups'] as $group) {
      foreach ($group['entries'] as $row) {
        if ((int) $row['entry_id'] === $entryId) {
          return [
            'has_result' => TRUE,
            'place' => $row['place'],
            'in_top3' => $row['in_top3'],
            'score' => $row['score'],
            'score_label' => $row['score_label'],
            'votes' => $row['votes'],
            'jury_score' => $row['jury_score'],
            'jury_score_label' => $row['jury_score_label'],
            'jury_count' => $row['jury_count'],
            'group_name' => $group['name'],
            'group_tid' => $group['tid'],
            'entries_in_group' => $group['entry_count'],
            'special' => $row['special'],
          ];
        }
      }
    }
    return $empty;
  }

  /**
   * Форматирует балл: 86 или 81,6.
   */
  private function formatScore(float $score): string {
    $rounded = round($score, 1);
    if (abs($rounded - round($rounded)) < 0.001) {
      return (string) (int) round($rounded);
    }
    return rtrim(rtrim(number_format($rounded, 1, ',', ''), '0'), ',');
  }

}
