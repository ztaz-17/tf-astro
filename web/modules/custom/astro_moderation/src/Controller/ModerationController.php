<?php

declare(strict_types=1);

namespace Drupal\astro_moderation\Controller;

use Drupal\astro_moderation\Entity\CommentReportInterface;
use Drupal\astro_moderation\Entity\ContestReportInterface;
use Drupal\astro_moderation\Entity\ForumReportInterface;
use Drupal\astro_moderation\Entity\ModerationLogInterface;
use Drupal\astro_moderation\ModerationManagerInterface;
use Drupal\comment\CommentInterface;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Очередь жалоб и журнал модерации для модераторов.
 */
final class ModerationController extends ControllerBase {

  /**
   * Конструктор контроллера.
   */
  public function __construct(
    private readonly DateFormatterInterface $dateFormatter,
    private readonly ModerationManagerInterface $moderationManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('date.formatter'),
      $container->get('astro_moderation.manager'),
    );
  }

  /**
   * Доступ к форме жалобы: комментарий опубликован и материал доступен.
   */
  public function reportAccess(CommentInterface $comment, AccountInterface $account): AccessResultInterface {
    // Скрытый комментарий и свой комментарий не запрещаем на уровне доступа:
    // форма показывает понятное сообщение («жалоба не нужна», «нельзя
    // жаловаться на свой»). Проверяем только доступность материала.
    $access = AccessResult::allowed()
      ->addCacheableDependency($comment)
      ->cachePerPermissions();

    $entity = $comment->getCommentedEntity();
    if ($entity === NULL) {
      return AccessResult::forbidden('Материал комментария не найден.')
        ->addCacheableDependency($comment)
        ->cachePerPermissions();
    }

    return $access->andIf($entity->access('view', $account, TRUE));
  }

  /**
   * Доступ к форме жалобы на тему форума.
   *
   * Скрытую тему не запрещаем на уровне доступа: форма показывает
   * понятное сообщение. Проверяем только, что узел - тема форума.
   */
  public function reportForumTopicAccess(NodeInterface $node, AccountInterface $account): AccessResultInterface {
    return AccessResult::allowedIf($node->bundle() === 'forum_topic')
      ->addCacheableDependency($node)
      ->cachePerPermissions();
  }

  /**
   * Доступ к форме жалобы на работу конкурса.
   *
   * Скрытую/дисквалифицированную работу не запрещаем на уровне доступа:
   * форма показывает понятное сообщение. Проверяем только bundle.
   */
  public function reportContestEntryAccess(NodeInterface $node, AccountInterface $account): AccessResultInterface {
    return AccessResult::allowedIf($node->bundle() === 'contest_entry')
      ->addCacheableDependency($node)
      ->cachePerPermissions();
  }

  /**
   * Очередь жалоб: список, фильтр по статусу, действия модератора.
   */
  public function reports(Request $request): array {
    $storage = $this->entityTypeManager()->getStorage('comment_report');

    $allowedStatuses = ['all', 'new', 'resolved', 'rejected'];
    $status = (string) $request->query->get('status', 'all');
    if (!in_array($status, $allowedStatuses, TRUE)) {
      $status = 'all';
    }

    $counts = ['all' => 0, 'new' => 0, 'resolved' => 0, 'rejected' => 0];
    foreach (['new', 'resolved', 'rejected'] as $reportStatus) {
      $counts[$reportStatus] = (int) $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('status', $reportStatus)
        ->count()
        ->execute();
      $counts['all'] += $counts[$reportStatus];
    }

    $query = $storage->getQuery()
      ->accessCheck(FALSE)
      // Новые жалобы первыми, внутри группы - свежие сверху.
      ->sort('status', 'ASC')
      ->sort('created', 'DESC')
      ->sort('id', 'DESC')
      ->pager(50);
    if ($status !== 'all') {
      $query->condition('status', $status);
    }
    $ids = $query->execute();
    $reports = $ids ? $storage->loadMultiple($ids) : [];

    $items = [];
    foreach ($reports as $report) {
      if ($report instanceof CommentReportInterface) {
        $items[] = $this->buildReportItem($report);
      }
    }

    $statusLabels = [
      'all' => 'Все',
      'new' => 'Новые',
      'resolved' => 'Решённые',
      'rejected' => 'Отклонённые',
    ];
    $filters = [];
    foreach ($statusLabels as $key => $label) {
      $options = [];
      if ($key !== 'all') {
        $options['query'] = ['status' => $key];
      }
      $filters[] = [
        'key' => $key,
        'label' => $label,
        'count' => $counts[$key],
        'url' => Url::fromRoute('astro_moderation.reports', [], $options),
        'active' => $key === $status,
      ];
    }

    return [
      '#theme' => 'astro_moderation_reports',
      '#reports' => $items,
      '#filters' => $filters,
      '#status' => $status,
      '#counts' => $counts,
      '#log_url' => Url::fromRoute('astro_moderation.log'),
      '#comments_url' => Url::fromRoute('comment.admin'),
      '#forum_reports_url' => Url::fromRoute('astro_moderation.forum_reports', [], ['query' => ['status' => 'all']]),
      '#contest_reports_url' => Url::fromRoute('astro_moderation.contest_reports', [], ['query' => ['status' => 'all']]),
      '#has_reports' => !empty($items),
      '#pager' => ['#type' => 'pager'],
      '#attached' => ['library' => ['astro_moderation/moderation']],
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * Журнал действий модерации: свежие записи сверху.
   */
  public function log(Request $request): array {
    $storage = $this->entityTypeManager()->getStorage('moderation_log');

    // Фильтры журнала: ключ в URL => подпись и список action-значений.
    $actionFilters = [
      'all' => ['label' => 'Все действия', 'actions' => NULL],
      'comment_hidden' => ['label' => 'Скрытие комментариев', 'actions' => [ModerationLogInterface::ACTION_COMMENT_HIDDEN]],
      'comment_restored' => ['label' => 'Восстановление комментариев', 'actions' => [ModerationLogInterface::ACTION_COMMENT_RESTORED]],
      'report_rejected' => ['label' => 'Отклонение жалоб на комментарии', 'actions' => [ModerationLogInterface::ACTION_REPORT_REJECTED]],
      'forum_topic_hidden' => ['label' => 'Скрытие тем', 'actions' => [ModerationLogInterface::ACTION_FORUM_TOPIC_HIDDEN]],
      'forum_topic_restored' => ['label' => 'Восстановление тем', 'actions' => [ModerationLogInterface::ACTION_FORUM_TOPIC_RESTORED]],
      'forum_report_rejected' => ['label' => 'Отклонение жалоб на темы', 'actions' => [ModerationLogInterface::ACTION_FORUM_REPORT_REJECTED]],
      'user_blocked' => ['label' => 'Блокировки', 'actions' => [ModerationLogInterface::ACTION_USER_BLOCKED]],
      'forum_moderation' => ['label' => 'Закрепление/закрытие/перенос', 'actions' => [
        ModerationLogInterface::ACTION_FORUM_TOPIC_PINNED,
        ModerationLogInterface::ACTION_FORUM_TOPIC_UNPINNED,
        ModerationLogInterface::ACTION_FORUM_TOPIC_CLOSED,
        ModerationLogInterface::ACTION_FORUM_TOPIC_OPENED,
        ModerationLogInterface::ACTION_FORUM_TOPIC_MOVED,
      ]],
      'contest_entries' => ['label' => 'Работы конкурса', 'actions' => [
        ModerationLogInterface::ACTION_CONTEST_ENTRY_PUBLISHED,
        ModerationLogInterface::ACTION_CONTEST_ENTRY_REJECTED,
        ModerationLogInterface::ACTION_CONTEST_ENTRY_DISQUALIFIED,
      ]],
      'contest_report_rejected' => ['label' => 'Жалобы на работы', 'actions' => [ModerationLogInterface::ACTION_CONTEST_REPORT_REJECTED]],
      'contest_results_published' => ['label' => 'Итоги конкурсов', 'actions' => [ModerationLogInterface::ACTION_CONTEST_RESULTS_PUBLISHED]],
      'contest_votes' => ['label' => 'Голоса', 'actions' => [
        ModerationLogInterface::ACTION_CONTEST_VOTE_CHANGED,
        ModerationLogInterface::ACTION_CONTEST_VOTE_ANNULLED,
      ]],
    ];
    $action = (string) $request->query->get('action', 'all');
    // Любое известное action-значение можно запросить и напрямую
    // (?action=contest_entry_rejected): добавляем его как отдельный фильтр.
    if (!array_key_exists($action, $actionFilters) && isset(ModerationLogInterface::ACTION_LABELS[$action])) {
      $actionFilters[$action] = [
        'label' => ModerationLogInterface::ACTION_LABELS[$action],
        'actions' => [$action],
      ];
    }
    if (!array_key_exists($action, $actionFilters)) {
      $action = 'all';
    }

    $counts = ['all' => (int) $storage->getQuery()->accessCheck(FALSE)->count()->execute()];
    foreach ($actionFilters as $key => $filter) {
      if ($key === 'all' || $filter['actions'] === NULL) {
        continue;
      }
      $counts[$key] = (int) $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('action', $filter['actions'], 'IN')
        ->count()
        ->execute();
    }

    $query = $storage->getQuery()
      ->accessCheck(FALSE)
      ->sort('created', 'DESC')
      ->sort('id', 'DESC')
      ->pager(50);
    if ($action !== 'all') {
      $query->condition('action', $actionFilters[$action]['actions'], 'IN');
    }
    $ids = $query->execute();
    $logs = $ids ? $storage->loadMultiple($ids) : [];

    $entries = [];
    foreach ($logs as $log) {
      if ($log instanceof ModerationLogInterface) {
        $entries[] = $this->buildLogEntry($log);
      }
    }

    $filters = [];
    foreach ($actionFilters as $key => $filter) {
      $options = [];
      if ($key !== 'all') {
        $options['query'] = ['action' => $key];
      }
      $filters[] = [
        'key' => $key,
        'label' => $filter['label'],
        'count' => $counts[$key],
        'url' => Url::fromRoute('astro_moderation.log', [], $options),
        'active' => $key === $action,
      ];
    }

    return [
      '#theme' => 'astro_moderation_log',
      '#entries' => $entries,
      '#filters' => $filters,
      '#action' => $action,
      '#counts' => $counts,
      '#has_entries' => !empty($entries),
      '#reports_url' => Url::fromRoute('astro_moderation.reports', [], ['query' => ['status' => 'all']]),
      '#forum_reports_url' => Url::fromRoute('astro_moderation.forum_reports', [], ['query' => ['status' => 'all']]),
      '#contest_reports_url' => Url::fromRoute('astro_moderation.contest_reports', [], ['query' => ['status' => 'all']]),
      '#pager' => ['#type' => 'pager'],
      '#attached' => ['library' => ['astro_moderation/moderation']],
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * Очередь жалоб на темы форума.
   */
  public function forumReports(Request $request): array {
    $storage = $this->entityTypeManager()->getStorage('forum_report');

    $allowedStatuses = ['all', 'new', 'resolved', 'rejected'];
    $status = (string) $request->query->get('status', 'all');
    if (!in_array($status, $allowedStatuses, TRUE)) {
      $status = 'all';
    }

    $counts = ['all' => 0, 'new' => 0, 'resolved' => 0, 'rejected' => 0];
    foreach (['new', 'resolved', 'rejected'] as $reportStatus) {
      $counts[$reportStatus] = (int) $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('status', $reportStatus)
        ->count()
        ->execute();
      $counts['all'] += $counts[$reportStatus];
    }

    $query = $storage->getQuery()
      ->accessCheck(FALSE)
      ->sort('status', 'ASC')
      ->sort('created', 'DESC')
      ->sort('id', 'DESC')
      ->pager(50);
    if ($status !== 'all') {
      $query->condition('status', $status);
    }
    $ids = $query->execute();
    $reports = $ids ? $storage->loadMultiple($ids) : [];

    $items = [];
    foreach ($reports as $report) {
      if ($report instanceof ForumReportInterface) {
        $items[] = $this->buildForumReportItem($report);
      }
    }

    $statusLabels = [
      'all' => 'Все',
      'new' => 'Новые',
      'resolved' => 'Решённые',
      'rejected' => 'Отклонённые',
    ];
    $filters = [];
    foreach ($statusLabels as $key => $label) {
      $options = [];
      if ($key !== 'all') {
        $options['query'] = ['status' => $key];
      }
      $filters[] = [
        'key' => $key,
        'label' => $label,
        'count' => $counts[$key],
        'url' => Url::fromRoute('astro_moderation.forum_reports', [], $options),
        'active' => $key === $status,
      ];
    }

    return [
      '#theme' => 'astro_moderation_forum_reports',
      '#reports' => $items,
      '#filters' => $filters,
      '#status' => $status,
      '#counts' => $counts,
      '#log_url' => Url::fromRoute('astro_moderation.log'),
      '#forum_reports_url' => Url::fromRoute('astro_moderation.forum_reports', [], ['query' => ['status' => 'all']]),
      '#reports_url' => Url::fromRoute('astro_moderation.reports', [], ['query' => ['status' => 'all']]),
      '#contest_reports_url' => Url::fromRoute('astro_moderation.contest_reports', [], ['query' => ['status' => 'all']]),
      '#has_reports' => !empty($items),
      '#pager' => ['#type' => 'pager'],
      '#attached' => ['library' => ['astro_moderation/moderation']],
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * Готовит данные одной жалобы на тему для шаблона очереди.
   */
  private function buildForumReportItem(ForumReportInterface $report): array {
    $reportId = (int) $report->id();
    $status = $report->getStatus();

    $topic = $report->getTopic();
    $topicInfo = [
      'exists' => FALSE,
      'id' => $report->getTopicId() ?? 0,
      'title' => '',
      'url' => NULL,
      'author_name' => '',
      'author_id' => 0,
      'author_url' => NULL,
      'excerpt' => '',
      'category' => '',
      'created' => '',
      'published' => FALSE,
      'status_label' => '',
    ];
    if ($topic instanceof NodeInterface && $topic->bundle() === 'forum_topic') {
      $data = $this->moderationManager->getForumTopicData($topic, 260);
      $topicInfo = [
        'exists' => TRUE,
        'id' => $data['id'],
        'title' => $data['title'],
        'url' => $data['url'],
        'author_name' => $data['author_name'],
        'author_id' => $data['author_id'],
        'author_url' => $data['author_url'],
        'excerpt' => $data['excerpt'],
        'category' => $data['category'],
        'created' => $this->dateFormatter->format($data['created'], 'astro_date_datetime'),
        'published' => $data['published'],
        'status_label' => $data['published'] ? 'Тема опубликована' : 'Тема скрыта',
      ];
    }

    $reporter = $report->get('uid')->entity;
    if ($reporter instanceof UserInterface) {
      $reporterName = trim((string) $reporter->getDisplayName());
    }
    elseif ($report->getReporterId() > 0) {
      $reporterName = (string) $this->t('Пользователь удалён');
    }
    else {
      $reporterName = (string) $this->t('Пользователь #@id', ['@id' => $report->getReporterId()]);
    }
    if ($reporterName === '') {
      $reporterName = (string) $this->t('Пользователь удалён');
    }
    $reporterUrl = $reporter instanceof UserInterface && (int) $reporter->id() > 0
      ? Url::fromRoute('entity.user.canonical', ['user' => $reporter->id()])
      : NULL;

    $moderator = $report->getModerator();
    if ($moderator instanceof UserInterface) {
      $moderatorName = trim((string) $moderator->getDisplayName());
    }
    elseif ($report->getModeratorId() !== NULL) {
      $moderatorName = (string) $this->t('Пользователь удалён');
    }
    else {
      $moderatorName = '';
    }

    $actions = [];
    if ($topicInfo['exists']) {
      if ($topicInfo['published']) {
        if ($status === ForumReportInterface::STATUS_NEW) {
          $actions[] = [
            'label' => $this->t('Скрыть тему'),
            'url' => Url::fromRoute('astro_moderation.forum_report_hide', ['forum_report' => $reportId]),
            'variant' => 'danger',
          ];
          $actions[] = [
            'label' => $this->t('Отклонить жалобу'),
            'url' => Url::fromRoute('astro_moderation.forum_report_reject', ['forum_report' => $reportId]),
            'variant' => 'secondary',
          ];
        }
      }
      else {
        $actions[] = [
          'label' => $this->t('Восстановить тему'),
          'url' => Url::fromRoute('astro_moderation.forum_report_restore', ['forum_report' => $reportId]),
          'variant' => 'primary',
        ];
        if ($status === ForumReportInterface::STATUS_NEW) {
          $actions[] = [
            'label' => $this->t('Отклонить жалобу'),
            'url' => Url::fromRoute('astro_moderation.forum_report_reject', ['forum_report' => $reportId]),
            'variant' => 'secondary',
          ];
        }
      }
      $blockAction = $this->blockAuthorAction((int) $topicInfo['author_id'], 'forum');
      if ($blockAction !== NULL) {
        $actions[] = $blockAction;
      }
    }

    return [
      'id' => $reportId,
      'status' => $status,
      'status_label' => $report->getStatusLabel(),
      'reason_label' => $this->moderationManager->getReasonLabel($report->getReason()),
      'note' => $report->getNote(),
      'created' => $this->dateFormatter->format($report->getCreatedTime(), 'astro_date_datetime'),
      'reporter_name' => $reporterName,
      'reporter_url' => $reporterUrl,
      'moderator_name' => $moderatorName,
      'resolution_note' => $report->getResolutionNote(),
      'topic' => $topicInfo,
      'actions' => $actions,
    ];
  }

  /**
   * Кнопка «Заблокировать автора» для очереди, если автора можно блокировать.
   */
  private function blockAuthorAction(int $authorId, string $source): ?array {
    if ($authorId <= 0 || !$this->moderationManager->canBlockUser($authorId)) {
      return NULL;
    }

    return [
      'label' => $this->t('Заблокировать автора'),
      'url' => Url::fromRoute('astro_moderation.block_user', ['user' => $authorId], ['query' => ['source' => $source]]),
      'variant' => 'danger',
    ];
  }

  /**
   * Очередь жалоб на работы конкурса.
   */
  public function contestReports(Request $request): array {
    $storage = $this->entityTypeManager()->getStorage('contest_report');

    $allowedStatuses = ['all', 'new', 'resolved', 'rejected'];
    $status = (string) $request->query->get('status', 'all');
    if (!in_array($status, $allowedStatuses, TRUE)) {
      $status = 'all';
    }

    $counts = ['all' => 0, 'new' => 0, 'resolved' => 0, 'rejected' => 0];
    foreach (['new', 'resolved', 'rejected'] as $reportStatus) {
      $counts[$reportStatus] = (int) $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('status', $reportStatus)
        ->count()
        ->execute();
      $counts['all'] += $counts[$reportStatus];
    }

    $query = $storage->getQuery()
      ->accessCheck(FALSE)
      ->sort('status', 'ASC')
      ->sort('created', 'DESC')
      ->sort('id', 'DESC')
      ->pager(50);
    if ($status !== 'all') {
      $query->condition('status', $status);
    }
    $ids = $query->execute();
    $reports = $ids ? $storage->loadMultiple($ids) : [];

    $items = [];
    foreach ($reports as $report) {
      if ($report instanceof ContestReportInterface) {
        $items[] = $this->buildContestReportItem($report);
      }
    }

    $statusLabels = [
      'all' => 'Все',
      'new' => 'Новые',
      'resolved' => 'Решённые',
      'rejected' => 'Отклонённые',
    ];
    $filters = [];
    foreach ($statusLabels as $key => $label) {
      $options = [];
      if ($key !== 'all') {
        $options['query'] = ['status' => $key];
      }
      $filters[] = [
        'key' => $key,
        'label' => $label,
        'count' => $counts[$key],
        'url' => Url::fromRoute('astro_moderation.contest_reports', [], $options),
        'active' => $key === $status,
      ];
    }

    return [
      '#theme' => 'astro_moderation_contest_reports',
      '#reports' => $items,
      '#filters' => $filters,
      '#status' => $status,
      '#counts' => $counts,
      '#log_url' => Url::fromRoute('astro_moderation.log'),
      '#contest_reports_url' => Url::fromRoute('astro_moderation.contest_reports', [], ['query' => ['status' => 'all']]),
      '#forum_reports_url' => Url::fromRoute('astro_moderation.forum_reports', [], ['query' => ['status' => 'all']]),
      '#reports_url' => Url::fromRoute('astro_moderation.reports', [], ['query' => ['status' => 'all']]),
      '#has_reports' => !empty($items),
      '#pager' => ['#type' => 'pager'],
      '#attached' => ['library' => ['astro_moderation/moderation']],
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * Готовит данные одной жалобы на работу для шаблона очереди.
   */
  private function buildContestReportItem(ContestReportInterface $report): array {
    $reportId = (int) $report->id();
    $status = $report->getStatus();

    $entry = $report->getEntry();
    $entryInfo = [
      'exists' => FALSE,
      'id' => $report->getEntryId() ?? 0,
      'title' => '',
      'url' => NULL,
      'author_id' => 0,
      'author_name' => '',
      'author_url' => NULL,
      'excerpt' => '',
      'contest_title' => '',
      'nomination' => '',
      'age_category' => '',
      'status' => '',
      'status_label' => '',
      'public' => FALSE,
      'created' => '',
    ];
    if ($entry instanceof NodeInterface && $entry->bundle() === 'contest_entry') {
      $data = $this->moderationManager->getContestEntryData($entry, 260);
      $entryInfo = [
        'exists' => TRUE,
        'id' => $data['id'],
        'title' => $data['title'],
        'url' => $data['url'],
        'author_id' => $data['author_id'],
        'author_name' => $data['author_name'],
        'author_url' => $data['author_url'],
        'excerpt' => $data['excerpt'],
        'contest_title' => $data['contest_title'],
        'nomination' => $data['nomination'],
        'age_category' => $data['age_category'],
        'status' => $data['status'],
        'status_label' => $data['status_label'],
        'public' => $data['public'],
        'created' => $this->dateFormatter->format($data['created'], 'astro_date_datetime'),
      ];
    }

    $reporter = $report->get('uid')->entity;
    if ($reporter instanceof UserInterface) {
      $reporterName = trim((string) $reporter->getDisplayName());
    }
    elseif ($report->getReporterId() > 0) {
      $reporterName = (string) $this->t('Пользователь удалён');
    }
    else {
      $reporterName = (string) $this->t('Пользователь #@id', ['@id' => $report->getReporterId()]);
    }
    if ($reporterName === '') {
      $reporterName = (string) $this->t('Пользователь удалён');
    }
    $reporterUrl = $reporter instanceof UserInterface && (int) $reporter->id() > 0
      ? Url::fromRoute('entity.user.canonical', ['user' => $reporter->id()])
      : NULL;

    $moderator = $report->getModerator();
    if ($moderator instanceof UserInterface) {
      $moderatorName = trim((string) $moderator->getDisplayName());
    }
    elseif ($report->getModeratorId() !== NULL) {
      $moderatorName = (string) $this->t('Пользователь удалён');
    }
    else {
      $moderatorName = '';
    }

    $entryStatus = $entryInfo['status'];
    $entryPublic = $entryInfo['public'];
    $actions = [];
    if ($entryInfo['exists']) {
      $isNew = $status === ContestReportInterface::STATUS_NEW;
      $canRestore = in_array($entryStatus, ['rejected', 'disqualified'], TRUE);

      if ($isNew && $entryPublic) {
        $actions[] = [
          'label' => $this->t('Скрыть работу'),
          'url' => Url::fromRoute('astro_moderation.contest_report_hide', ['contest_report' => $reportId]),
          'variant' => 'danger',
        ];
      }
      if ($isNew && $entryStatus !== 'disqualified') {
        $actions[] = [
          'label' => $this->t('Дисквалифицировать'),
          'url' => Url::fromRoute('astro_moderation.contest_report_disqualify', ['contest_report' => $reportId]),
          'variant' => 'danger',
        ];
      }
      if ($isNew && $entryPublic) {
        $actions[] = [
          'label' => $this->t('Отклонить жалобу'),
          'url' => Url::fromRoute('astro_moderation.contest_report_reject', ['contest_report' => $reportId]),
          'variant' => 'secondary',
        ];
      }
      if (!$entryPublic && $canRestore && in_array($status, [ContestReportInterface::STATUS_NEW, ContestReportInterface::STATUS_RESOLVED, ContestReportInterface::STATUS_REJECTED], TRUE)) {
        $actions[] = [
          'label' => $this->t('Восстановить работу'),
          'url' => Url::fromRoute('astro_moderation.contest_report_restore', ['contest_report' => $reportId]),
          'variant' => 'primary',
        ];
      }
      if ($isNew && !$entryPublic) {
        $actions[] = [
          'label' => $this->t('Отклонить жалобу'),
          'url' => Url::fromRoute('astro_moderation.contest_report_reject', ['contest_report' => $reportId]),
          'variant' => 'secondary',
        ];
      }
      $blockAction = $this->blockAuthorAction((int) $entryInfo['author_id'], 'contest');
      if ($blockAction !== NULL) {
        $actions[] = $blockAction;
      }
    }

    return [
      'id' => $reportId,
      'status' => $status,
      'status_label' => $report->getStatusLabel(),
      'reason_label' => $this->moderationManager->getReasonLabel($report->getReason()),
      'note' => $report->getNote(),
      'created' => $this->dateFormatter->format($report->getCreatedTime(), 'astro_date_datetime'),
      'reporter_name' => $reporterName,
      'reporter_url' => $reporterUrl,
      'moderator_name' => $moderatorName,
      'resolution_note' => $report->getResolutionNote(),
      'entry' => $entryInfo,
      'actions' => $actions,
    ];
  }

  /**
   * Готовит данные одной жалобы для шаблона очереди.
   */
  private function buildReportItem(CommentReportInterface $report): array {
    $reportId = (int) $report->id();
    $status = $report->getStatus();

    $comment = $report->getComment();
    $commentInfo = [
      'exists' => FALSE,
      'id' => $report->getCommentId() ?? 0,
      'author_id' => 0,
      'author_name' => '',
      'author_url' => NULL,
      'excerpt' => '',
      'node_title' => '',
      'url' => NULL,
      'published' => FALSE,
      'created' => '',
      'status_label' => '',
    ];
    if ($comment instanceof CommentInterface) {
      $data = $this->moderationManager->getCommentData($comment, 240);
      $commentInfo = [
        'exists' => TRUE,
        'id' => $data['id'],
        'author_id' => $data['author_id'] ?? 0,
        'author_name' => $data['author_name'],
        'author_url' => $data['author_url'],
        'excerpt' => $data['excerpt'],
        'node_title' => $data['node_title'],
        'url' => $data['url'],
        'published' => $data['published'],
        'created' => $this->dateFormatter->format($data['created'], 'astro_date_datetime'),
        'status_label' => $data['published'] ? 'Опубликован' : 'Скрыт',
      ];
    }

    $reporter = $report->get('uid')->entity;
    if ($reporter instanceof UserInterface) {
      $reporterName = trim((string) $reporter->getDisplayName());
    }
    elseif ($report->getReporterId() > 0) {
      $reporterName = (string) $this->t('Пользователь удалён');
    }
    else {
      $reporterName = (string) $this->t('Пользователь #@id', ['@id' => $report->getReporterId()]);
    }
    if ($reporterName === '') {
      $reporterName = (string) $this->t('Пользователь удалён');
    }
    $reporterUrl = $reporter instanceof UserInterface && (int) $reporter->id() > 0
      ? Url::fromRoute('entity.user.canonical', ['user' => $reporter->id()])
      : NULL;

    $moderator = $report->getModerator();
    if ($moderator instanceof UserInterface) {
      $moderatorName = trim((string) $moderator->getDisplayName());
    }
    elseif ($report->getModeratorId() !== NULL) {
      $moderatorName = (string) $this->t('Пользователь удалён');
    }
    else {
      $moderatorName = '';
    }

    $actions = [];
    if ($commentInfo['exists']) {
      if ($commentInfo['published']) {
        // Скрыть или отклонить можно только новую жалобу: по закрытой
        // жалобе повторные действия недоступны (см. moderation.queue).
        if ($status === CommentReportInterface::STATUS_NEW) {
          $actions[] = [
            'label' => $this->t('Скрыть комментарий'),
            'url' => Url::fromRoute('astro_moderation.report_hide', ['comment_report' => $reportId]),
            'variant' => 'danger',
          ];
          $actions[] = [
            'label' => $this->t('Отклонить жалобу'),
            'url' => Url::fromRoute('astro_moderation.report_reject', ['comment_report' => $reportId]),
            'variant' => 'secondary',
          ];
        }
      }
      else {
        // Скрытый комментарий можно вернуть по любой жалобе на него:
        // статус жалобы останется прежним (решена/отклонена).
        $actions[] = [
          'label' => $this->t('Восстановить комментарий'),
          'url' => Url::fromRoute('astro_moderation.report_restore', ['comment_report' => $reportId]),
          'variant' => 'primary',
        ];
        if ($status === CommentReportInterface::STATUS_NEW) {
          $actions[] = [
            'label' => $this->t('Отклонить жалобу'),
            'url' => Url::fromRoute('astro_moderation.report_reject', ['comment_report' => $reportId]),
            'variant' => 'secondary',
          ];
        }
      }
      $blockAction = $this->blockAuthorAction((int) $commentInfo['author_id'], 'comments');
      if ($blockAction !== NULL) {
        $actions[] = $blockAction;
      }
    }

    return [
      'id' => $reportId,
      'status' => $status,
      'status_label' => $report->getStatusLabel(),
      'reason_label' => $this->moderationManager->getReasonLabel($report->getReason()),
      'details' => $report->getDetails(),
      'created' => $this->dateFormatter->format($report->getCreatedTime(), 'astro_date_datetime'),
      'reporter_name' => $reporterName,
      'reporter_url' => $reporterUrl,
      'moderator_name' => $moderatorName,
      'resolution_note' => $report->getResolutionNote(),
      'comment' => $commentInfo,
      'actions' => $actions,
    ];
  }

  /**
   * Готовит данные одной записи журнала для шаблона.
   */
  private function buildLogEntry(ModerationLogInterface $log): array {
    $actor = $log->get('uid')->entity;
    if ($actor instanceof UserInterface) {
      $actorName = trim((string) $actor->getDisplayName());
    }
    elseif ($log->getActorId() > 0) {
      $actorName = (string) $this->t('Пользователь удалён');
    }
    else {
      $actorName = (string) $this->t('Система');
    }
    if ($actorName === '') {
      $actorName = (string) $this->t('Пользователь удалён');
    }
    $actorUrl = $actor instanceof UserInterface && (int) $actor->id() > 0
      ? Url::fromRoute('entity.user.canonical', ['user' => $actor->id()])
      : NULL;

    $targetType = $log->getTargetType();
    $targetId = $log->getTargetId();
    $targetLabel = '';
    $targetUrl = NULL;

    if ($targetType === 'comment') {
      $comment = $targetId > 0 ? $this->entityTypeManager()->getStorage('comment')->load($targetId) : NULL;
      if ($comment instanceof CommentInterface) {
        $data = $this->moderationManager->getCommentData($comment, 0);
        $targetLabel = (string) $this->t('Комментарий #@id', ['@id' => $targetId]);
        $targetUrl = $data['url'];
      }
      else {
        $targetLabel = (string) $this->t('Комментарий #@id (удалён)', ['@id' => $targetId]);
      }
    }
    elseif ($targetType === 'comment_report') {
      $report = $targetId > 0 ? $this->entityTypeManager()->getStorage('comment_report')->load($targetId) : NULL;
      if ($report instanceof CommentReportInterface) {
        $targetLabel = (string) $this->t('Жалоба #@id', ['@id' => $targetId]);
      }
      else {
        $targetLabel = (string) $this->t('Жалоба #@id (не найдена)', ['@id' => $targetId]);
      }
      $targetUrl = Url::fromRoute('astro_moderation.reports', [], [
        'query' => ['status' => 'all'],
        'fragment' => 'report-' . $targetId,
      ]);
    }
    elseif ($targetType === 'forum_topic') {
      $node = $targetId > 0 ? $this->entityTypeManager()->getStorage('node')->load($targetId) : NULL;
      if ($node instanceof NodeInterface && $node->bundle() === 'forum_topic') {
        $targetLabel = (string) $this->t('Тема #@id', ['@id' => $targetId]);
        try {
          $targetUrl = $node->toUrl('canonical');
        }
        catch (\Throwable) {
          $targetUrl = NULL;
        }
      }
      else {
        $targetLabel = (string) $this->t('Тема #@id (удалена)', ['@id' => $targetId]);
      }
    }
    elseif ($targetType === 'forum_report') {
      $report = $targetId > 0 ? $this->entityTypeManager()->getStorage('forum_report')->load($targetId) : NULL;
      if ($report instanceof ForumReportInterface) {
        $targetLabel = (string) $this->t('Жалоба #@id', ['@id' => $targetId]);
      }
      else {
        $targetLabel = (string) $this->t('Жалоба #@id (не найдена)', ['@id' => $targetId]);
      }
      $targetUrl = Url::fromRoute('astro_moderation.forum_reports', [], [
        'query' => ['status' => 'all'],
        'fragment' => 'report-' . $targetId,
      ]);
    }
    elseif ($targetType === 'contest_entry') {
      $node = $targetId > 0 ? $this->entityTypeManager()->getStorage('node')->load($targetId) : NULL;
      if ($node instanceof NodeInterface && $node->bundle() === 'contest_entry') {
        $targetLabel = (string) $this->t('Работа #@id', ['@id' => $targetId]);
        try {
          $targetUrl = $node->toUrl('canonical');
        }
        catch (\Throwable) {
          $targetUrl = NULL;
        }
      }
      else {
        $targetLabel = (string) $this->t('Работа #@id (удалена)', ['@id' => $targetId]);
      }
    }
    elseif ($targetType === 'contest_report') {
      $report = $targetId > 0 ? $this->entityTypeManager()->getStorage('contest_report')->load($targetId) : NULL;
      if ($report instanceof ContestReportInterface) {
        $targetLabel = (string) $this->t('Жалоба #@id', ['@id' => $targetId]);
      }
      else {
        $targetLabel = (string) $this->t('Жалоба #@id (не найдена)', ['@id' => $targetId]);
      }
      $targetUrl = Url::fromRoute('astro_moderation.contest_reports', [], [
        'query' => ['status' => 'all'],
        'fragment' => 'report-' . $targetId,
      ]);
    }
    elseif ($targetType === 'contest' || $targetType === 'node') {
      $node = $targetId > 0 ? $this->entityTypeManager()->getStorage('node')->load($targetId) : NULL;
      if ($node instanceof NodeInterface) {
        if ($node->bundle() === 'contest') {
          $targetLabel = (string) $this->t('Конкурс #@id', ['@id' => $targetId]);
        }
        elseif ($node->bundle() === 'contest_entry') {
          $targetLabel = (string) $this->t('Работа #@id', ['@id' => $targetId]);
        }
        else {
          $targetLabel = (string) $this->t('Материал #@id', ['@id' => $targetId]);
        }
        try {
          $targetUrl = $node->toUrl('canonical');
        }
        catch (\Throwable) {
          $targetUrl = NULL;
        }
      }
      else {
        $targetLabel = (string) $this->t('Объект #@id (удалён)', ['@id' => $targetId]);
      }
    }
    elseif ($targetType === 'user') {
      $user = $targetId > 0 ? $this->entityTypeManager()->getStorage('user')->load($targetId) : NULL;
      if ($user instanceof UserInterface) {
        $name = trim((string) $user->getDisplayName());
        $targetLabel = (string) $this->t('Пользователь @name (#@id)', ['@name' => $name, '@id' => $targetId]);
        $targetUrl = Url::fromRoute('entity.user.canonical', ['user' => $targetId]);
      }
      else {
        $targetLabel = (string) $this->t('Пользователь #@id (удалён)', ['@id' => $targetId]);
      }
    }
    else {
      $targetLabel = $targetType . ':' . $targetId;
    }

    $action = $log->getAction();
    $reason = trim($log->getReason());

    return [
      'id' => (int) $log->id(),
      'action' => $action,
      'action_label' => $log->getActionLabel(),
      'action_class' => $action,
      'actor_name' => $actorName,
      'actor_url' => $actorUrl,
      'target_label' => $targetLabel,
      'target_url' => $targetUrl,
      'reason' => $reason !== '' ? $reason : (string) $this->t('Без причины'),
      'created' => $this->dateFormatter->format($log->getCreatedTime(), 'astro_date_datetime'),
    ];
  }

}
