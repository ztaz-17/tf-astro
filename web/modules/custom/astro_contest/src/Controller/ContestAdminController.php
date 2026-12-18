<?php

declare(strict_types=1);

namespace Drupal\astro_contest\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\astro_contest\Entity\ContestVote;
use Drupal\astro_contest\Form\EntryPublishForm;
use Drupal\astro_contest\Form\EntryReasonForm;
use Drupal\astro_contest\Service\ContestManager;
use Drupal\astro_contest\Service\ContestVoteManager;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Админ-страницы конкурсов: очередь заявок и голоса.
 *
 * Доступ - право moderate contests (маршруты). Очередь показывает заявки по
 * статусу с действиями «Опубликовать», «Отклонить», «Дисквалифицировать»
 * (формы Form API с CSRF, причины обязательны). Страница голосов позволяет
 * изменить или аннулировать голос с записью в журнал.
 */
final class ContestAdminController extends ControllerBase {

  /**
   * Допустимые фильтры очереди.
   */
  private const QUEUE_STATUSES = ['moderation', 'published', 'rejected', 'disqualified', 'all'];

  /**
   * Конструктор контроллера.
   */
  public function __construct(
    private readonly ContestManager $manager,
    private readonly ContestVoteManager $voteManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('astro_contest.manager'),
      $container->get('astro_contest.vote_manager'),
    );
  }

  /**
   * Очередь заявок: /admin/community/contest-entries.
   */
  public function entriesQueue(Request $request): array {
    $status = (string) $request->query->get('status', 'moderation');
    if (!in_array($status, self::QUEUE_STATUSES, TRUE)) {
      $status = 'moderation';
    }

    $filters = [];
    $filterLabels = [
      'moderation' => 'На модерации',
      'published' => 'Опубликованные',
      'rejected' => 'Отклонённые',
      'disqualified' => 'Дисквалифицированные',
      'all' => 'Все',
    ];
    $counts = $this->manager->queueCounts();
    foreach (self::QUEUE_STATUSES as $key) {
      $filters[] = [
        'key' => $key,
        'label' => $filterLabels[$key],
        'count' => (int) ($counts[$key] ?? 0),
        'url' => Url::fromRoute('astro_contest.entries_queue', [], ['query' => ['status' => $key]])->toString(),
        'active' => $key === $status,
      ];
    }

    $cards = [];
    foreach ($this->manager->entriesForQueue($status) as $entry) {
      $data = $this->manager->entryData($entry, ['excerpt_length' => 220]);
      $eid = (int) $entry->id();
      $entryStatus = $data['status'];
      $forms = [];
      if ($entryStatus !== 'published') {
        $forms['publish'] = _astro_contest_build_form(EntryPublishForm::class, 'astro_contest_entry_publish_' . $eid, $entry);
      }
      if ($entryStatus !== 'rejected') {
        $forms['reject'] = _astro_contest_build_form(EntryReasonForm::class, 'astro_contest_entry_reject_' . $eid, $entry, 'reject');
      }
      if ($entryStatus !== 'disqualified') {
        $forms['disqualify'] = _astro_contest_build_form(EntryReasonForm::class, 'astro_contest_entry_disqualify_' . $eid, $entry, 'disqualify');
      }
      $data['forms'] = $forms;
      $data['edit_url'] = $this->manager->entryEditUrl($entry);
      $cards[] = $data;
    }

    return [
      '#theme' => 'astro_contest_entries_queue',
      '#cards' => $cards,
      '#filters' => $filters,
      '#status' => $status,
      '#has_cards' => $cards !== [],
      '#votes_url' => Url::fromRoute('astro_contest.votes')->toString(),
      '#reports_url' => _astro_contest_optional_url('astro_moderation.contest_reports', [], ['query' => ['status' => 'all']]),
      '#log_url' => _astro_contest_optional_url('astro_moderation.log', [], ['query' => ['status' => 'all']]),
      '#attached' => ['library' => ['astro_contest/contest']],
      '#cache' => [
        'contexts' => ['user'],
        'max-age' => 0,
        'tags' => ['node_list:contest_entry', 'contest_vote_list'],
      ],
    ];
  }

  /**
   * Голоса на конкурсах: /admin/community/contest-votes.
   */
  public function votes(Request $request): array {
    $contestId = (int) $request->query->get('contest', 0);
    $contest = NULL;
    if ($contestId > 0) {
      $contest = $this->manager->loadContest($contestId);
      if ($contest === NULL) {
        $contestId = 0;
      }
    }

    // Список конкурсов для фильтра: все конкурсы, новые сверху.
    $storage = $this->entityTypeManager()->getStorage('node');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', ContestManager::BUNDLE_CONTEST)
      ->sort('created', 'DESC')
      ->execute();
    $contestOptions = [0 => 'Все конкурсы'];
    foreach ($storage->loadMultiple($ids) as $node) {
      if ($node instanceof NodeInterface) {
        $contestOptions[(int) $node->id()] = (string) $node->label();
      }
    }

    $rows = [];
    foreach ($this->voteManager->votesForAdmin($contestId > 0 ? $contestId : NULL, 200) as $vote) {
      if (!$vote instanceof ContestVote) {
        continue;
      }
      $voter = $this->manager->loadUser($vote->getUserId());
      $entry = $this->manager->loadEntry($vote->getEntryId());
      $voteContest = $this->manager->loadContest($vote->getContestId());
      $rows[] = [
        'id' => (int) $vote->id(),
        'voter' => [
          'id' => $vote->getUserId(),
          'name' => $voter ? (string) $voter->getDisplayName() : ('Пользователь #' . $vote->getUserId()),
          'url' => $voter ? $this->manager->userUrl($vote->getUserId()) : '',
        ],
        'contest' => [
          'id' => $vote->getContestId(),
          'title' => $voteContest ? (string) $voteContest->label() : ('Конкурс #' . $vote->getContestId()),
          'url' => $voteContest ? $this->manager->contestUrl($voteContest) : '',
        ],
        'nomination' => $this->manager->termName($vote->getNominationId()),
        'entry' => [
          'id' => $vote->getEntryId(),
          'title' => $entry ? (string) $entry->label() : ('Работа #' . $vote->getEntryId() . ' (удалена)'),
          'url' => $entry ? $this->manager->entryUrl($entry) : '',
        ],
        'created_label' => $vote->getCreatedTime() > 0 ? $this->manager->formatTimestamp((int) $vote->getCreatedTime(), TRUE) : '',
        'updated_label' => $vote->getUpdatedTime() > 0 ? $this->manager->formatTimestamp($vote->getUpdatedTime(), TRUE) : '',
        'change_url' => $this->voteManager->voteChangeUrl($vote),
        'annul_url' => $this->voteManager->voteAnnulUrl($vote),
      ];
    }

    return [
      '#theme' => 'astro_contest_votes',
      '#rows' => $rows,
      '#has_rows' => $rows !== [],
      '#contest_options' => $contestOptions,
      '#contest_id' => $contestId,
      '#contest' => $contest ? $this->manager->contestData($contest) : NULL,
      '#filter_action' => Url::fromRoute('astro_contest.votes')->toString(),
      '#queue_url' => Url::fromRoute('astro_contest.entries_queue')->toString(),
      '#reports_url' => _astro_contest_optional_url('astro_moderation.contest_reports', [], ['query' => ['status' => 'all']]),
      '#attached' => ['library' => ['astro_contest/contest']],
      '#cache' => [
        'contexts' => ['user'],
        'max-age' => 0,
        'tags' => ['contest_vote_list', 'node_list:contest_entry'],
      ],
    ];
  }

}
