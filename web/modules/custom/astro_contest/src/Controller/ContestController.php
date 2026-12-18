<?php

declare(strict_types=1);

namespace Drupal\astro_contest\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\astro_contest\Form\JuryEvaluationForm;
use Drupal\astro_contest\Service\ContestJuryManager;
use Drupal\astro_contest\Service\ContestManager;
use Drupal\astro_contest\Service\ContestResults;
use Drupal\astro_contest\Service\ContestVoteManager;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Страницы конкурсов для участников и жюри: «Мои заявки», кабинет жюри, оценка.
 */
final class ContestController extends ControllerBase {

  /**
   * Конструктор контроллера.
   */
  public function __construct(
    private readonly ContestManager $manager,
    private readonly ContestVoteManager $voteManager,
    private readonly ContestJuryManager $juryManager,
    private readonly ContestResults $results,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('astro_contest.manager'),
      $container->get('astro_contest.vote_manager'),
      $container->get('astro_contest.jury_manager'),
      $container->get('astro_contest.results'),
    );
  }

  /**
   * Доступ к кабинету жюри: назначенное жюри или администратор.
   */
  public static function juryAccess(NodeInterface $contest, AccountInterface $account): AccessResultInterface {
    $manager = \Drupal::service('astro_contest.manager');
    if (!$manager->isContest($contest)) {
      return AccessResult::forbidden('Это не конкурс.')->addCacheableDependency($contest)->cachePerPermissions();
    }
    $access = $manager->isJuryMember($contest, $account)
      ? AccessResult::allowed()
      : AccessResult::forbidden('Доступ только для жюри этого конкурса.');
    return $access
      ->addCacheableDependency($contest)
      ->cachePerPermissions()
      ->cachePerUser();
  }

  /**
   * Доступ к оценке работы жюри.
   */
  public static function juryEntryAccess(NodeInterface $contest, NodeInterface $entry, AccountInterface $account): AccessResultInterface {
    $manager = \Drupal::service('astro_contest.manager');
    if (!$manager->isContest($contest) || !$manager->isEntry($entry)) {
      return AccessResult::forbidden('Страница не найдена.')
        ->addCacheableDependency($contest)
        ->addCacheableDependency($entry)
        ->cachePerPermissions();
    }
    if (!$manager->isJuryMember($contest, $account)) {
      return AccessResult::forbidden('Доступ только для жюри этого конкурса.')
        ->addCacheableDependency($contest)
        ->addCacheableDependency($entry)
        ->cachePerPermissions()
        ->cachePerUser();
    }
    if ((int) ($entry->get('field_contest')->target_id ?? 0) !== (int) $contest->id()) {
      return AccessResult::forbidden('Работа относится к другому конкурсу.')
        ->addCacheableDependency($contest)
        ->addCacheableDependency($entry)
        ->cachePerPermissions();
    }
    if ($manager->entryStatus($entry) !== 'published' || !$entry->isPublished()) {
      return AccessResult::forbidden('Оценка доступна только для опубликованных работ.')
        ->addCacheableDependency($contest)
        ->addCacheableDependency($entry)
        ->cachePerPermissions();
    }
    return AccessResult::allowed()
      ->addCacheableDependency($contest)
      ->addCacheableDependency($entry)
      ->cachePerPermissions()
      ->cachePerUser();
  }

  /**
   * «Мои заявки»: /contests/my.
   */
  public function my(): array|RedirectResponse {
    $account = $this->currentUser();
    if ($account->isAnonymous()) {
      $destination = '/contests/my';
      try {
        $destination = Url::fromRoute('astro_contest.my')->toString();
      }
      catch (\Throwable) {
        // Оставляем запасной путь.
      }
      return new RedirectResponse($this->manager->loginUrl($destination), Response::HTTP_SEE_OTHER);
    }

    $uid = (int) $account->id();
    $entries = $this->manager->userEntries($uid);
    $items = [];
    foreach ($entries as $entry) {
      $data = $this->manager->entryData($entry, ['excerpt_length' => 0]);
      $data['votes'] = $this->voteManager->entryVoteCount($entry);
      $data['can_edit'] = $this->manager->canEditEntry($entry, $account);
      $data['view_url'] = $this->manager->entryUrl($entry);
      $items[] = $data;
    }

    $active = [];
    foreach ($this->manager->activeContests() as $contest) {
      $accepting = $this->manager->entryAccepting($contest);
      $active[] = [
        'id' => (int) $contest->id(),
        'title' => (string) $contest->label(),
        'url' => $this->manager->contestUrl($contest),
        'apply_url' => $this->manager->applyUrl($contest),
        'deadline_label' => $accepting['end_label'],
      ];
    }

    return [
      '#theme' => 'astro_contest_my',
      '#entries' => $items,
      '#active_contests' => $active,
      '#has_entries' => $items !== [],
      '#contests_url' => $this->manager->contestsListUrl(),
      '#attached' => ['library' => ['astro_contest/contest']],
      '#cache' => [
        'contexts' => ['user'],
        'max-age' => 0,
        'tags' => Cache::mergeTags(['node_list:contest_entry', 'contest_vote_list'], []),
      ],
    ];
  }

  /**
   * Кабинет жюри: /contests/{contest}/jury.
   */
  public function jury(NodeInterface $contest): array {
    if (!$this->manager->isContest($contest)) {
      throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException();
    }
    $account = $this->currentUser();
    $jurorId = (int) $account->id();
    $criteria = $this->manager->criteria($contest);
    $maxTotal = $this->manager->criteriaMaxTotal($criteria);
    $blind = $this->manager->juryBlind($contest);
    $isAdmin = $this->manager->isAdmin($account);
    $hideIdentity = $blind && !$isAdmin;
    $juryOpen = $this->manager->juryOpen($contest);

    $entries = $this->manager->publishedEntries($contest);
    $entryIds = array_map(static fn (NodeInterface $entry): int => (int) $entry->id(), $entries);
    $evaluations = $this->juryManager->evaluationsForJuror($entryIds, $jurorId);

    $rows = [];
    $index = 0;
    foreach ($entries as $entry) {
      $index++;
      $data = $this->manager->entryData($entry, ['blind' => $hideIdentity, 'excerpt_length' => 0]);
      $evaluation = $evaluations[(int) $entry->id()] ?? NULL;
      $normalized = 0.0;
      if ($evaluation !== NULL) {
        $normalized = $this->juryManager->normalizedScore($evaluation, $criteria);
      }
      $data['number'] = str_pad((string) $index, 2, '0', STR_PAD_LEFT);
      $data['eval'] = [
        'exists' => $evaluation !== NULL,
        'total' => $evaluation ? $evaluation->getTotal() : 0,
        'max_total' => $maxTotal,
        'normalized' => (int) round($normalized),
        'updated_label' => $evaluation ? $this->manager->formatTimestamp($evaluation->getUpdatedTime()) : '',
        'comment' => $evaluation ? $evaluation->getComment() : '',
      ];
      $data['evaluate_url'] = $this->manager->juryEntryUrl($contest, $entry);
      $data['action_label'] = $evaluation !== NULL
        ? ($juryOpen ? 'Изменить оценку' : 'Смотреть оценку')
        : ($juryOpen ? 'Оценить' : 'Открыть');
      $rows[] = $data;
    }

    $progress = $this->juryManager->progressForJury($entries, $jurorId);

    return [
      '#theme' => 'astro_contest_jury',
      '#contest' => $this->manager->contestData($contest),
      '#entries' => $rows,
      '#has_entries' => $rows !== [],
      '#progress' => $progress,
      '#blind' => $blind,
      '#is_admin' => $isAdmin,
      '#jury_open' => $juryOpen,
      '#criteria' => $criteria,
      '#max_total' => $maxTotal,
      '#results_url' => in_array($this->manager->contestStatus($contest), ['itogi', 'arkhiv'], TRUE)
        ? $this->manager->contestUrl($contest, [], 'results')
        : '',
      '#attached' => ['library' => ['astro_contest/contest']],
      '#cache' => [
        'contexts' => ['user'],
        'max-age' => 0,
        'tags' => ['node:' . (int) $contest->id(), 'node_list:contest_entry', 'jury_evaluation_list'],
      ],
    ];
  }

  /**
   * Оценка работы жюри: /contests/{contest}/jury/{entry}.
   */
  public function juryEntry(NodeInterface $contest, NodeInterface $entry): array {
    if (!$this->manager->isContest($contest) || !$this->manager->isEntry($entry)) {
      throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException();
    }
    $account = $this->currentUser();
    $jurorId = (int) $account->id();
    $criteria = $this->manager->criteria($contest);
    $maxTotal = $this->manager->criteriaMaxTotal($criteria);
    $blind = $this->manager->juryBlind($contest);
    $isAdmin = $this->manager->isAdmin($account);
    $hideIdentity = $blind && !$isAdmin;
    $juryOpen = $this->manager->juryOpen($contest);
    $readonly = !$juryOpen;

    $data = $this->manager->entryData($entry, ['blind' => $hideIdentity, 'excerpt_length' => 0]);
    $evaluation = $this->juryManager->evaluationFor($entry, $jurorId);
    $existingScores = $evaluation ? $evaluation->getScores() : [];
    $normalized = $evaluation ? $this->juryManager->normalizedScore($evaluation, $criteria) : 0.0;

    $criteriaRows = [];
    foreach ($criteria as $criterion) {
      $index = (int) $criterion['index'];
      $score = $existingScores[$index] ?? NULL;
      $criteriaRows[] = [
        'index' => $index,
        'title' => $criterion['title'],
        'max' => (int) $criterion['max'],
        'score' => $score,
        'score_label' => $score !== NULL ? (string) $score : '—',
        'has_score' => $score !== NULL,
      ];
    }

    $form = NULL;
    if (!$readonly && $this->manager->isJuryMember($contest, $account)) {
      $form = _astro_contest_build_form(JuryEvaluationForm::class, 'astro_contest_jury_evaluation_' . (int) $entry->id(), $contest, $entry);
    }

    return [
      '#theme' => 'astro_contest_jury_entry',
      '#contest' => $this->manager->contestData($contest),
      '#entry' => $data,
      '#blind' => $blind,
      '#is_admin' => $isAdmin,
      '#readonly' => $readonly,
      '#jury_open' => $juryOpen,
      '#criteria_rows' => $criteriaRows,
      '#evaluation' => [
        'exists' => $evaluation !== NULL,
        'total' => $evaluation ? $evaluation->getTotal() : 0,
        'max_total' => $maxTotal,
        'normalized' => (int) round($normalized),
        'comment' => $evaluation ? $evaluation->getComment() : '',
        'updated_label' => $evaluation ? $this->manager->formatTimestamp($evaluation->getUpdatedTime()) : '',
      ],
      '#form' => $form,
      '#back_url' => $this->manager->juryCabinetUrl($contest),
      '#results_url' => in_array($this->manager->contestStatus($contest), ['itogi', 'arkhiv'], TRUE)
        ? $this->manager->contestUrl($contest, [], 'results')
        : '',
      '#attached' => ['library' => ['astro_contest/contest']],
      '#cache' => [
        'contexts' => ['user'],
        'max-age' => 0,
        'tags' => ['node:' . (int) $contest->id(), 'node:' . (int) $entry->id(), 'jury_evaluation_list'],
      ],
    ];
  }

}
