<?php

declare(strict_types=1);

namespace Drupal\astro_forum\Service;

use Drupal\comment\CommentInterface;
use Drupal\Component\Utility\Html;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\PagerSelectExtender;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\file\FileInterface;
use Drupal\node\NodeInterface;
use Drupal\path_alias\AliasManagerInterface;
use Drupal\taxonomy\TermInterface;
use Drupal\user\UserInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Данные форума: форумы, темы, статистика, участники, поиск, просмотры.
 */
final class ForumManager {

  use StringTranslationTrait;

  /**
   * Тип материала темы форума.
   */
  public const BUNDLE = 'forum_topic';

  /**
   * Поле форума у темы.
   */
  public const FIELD_FORUM = 'field_forum_category';

  /**
   * Поле комментариев-ответов у темы.
   */
  public const COMMENT_FIELD = 'field_forum_comments';

  /**
   * Поле изображений темы.
   */
  public const FIELD_TOPIC_IMAGES = 'field_forum_images';

  /**
   * Поле изображений ответа.
   */
  public const FIELD_COMMENT_IMAGES = 'field_comment_images';

  /**
   * Поле закрепления темы.
   */
  public const FIELD_PINNED = 'field_forum_pinned';

  /**
   * Поле закрытия темы.
   */
  public const FIELD_CLOSED = 'field_forum_closed';

  /**
   * Допустимые сортировки тем.
   */
  public const SORTS = ['new', 'active', 'popular'];

  /**
   * Кэш имён авторов в рамках запроса.
   *
   * @var array<int, array{id: int, name: string, url: string|null, initial: string}>
   */
  private array $authorCache = [];

  /**
   * Конструктор.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly Connection $database,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly DateFormatterInterface $dateFormatter,
    private readonly AccountProxyInterface $currentUser,
    private readonly TimeInterface $time,
    private readonly ModuleHandlerInterface $moduleHandler,
    private readonly FileUrlGeneratorInterface $fileUrlGenerator,
    private readonly AliasManagerInterface $aliasManager,
    private readonly RequestStack $requestStack,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Настройки модуля с приведением типов.
   *
   * @return array<string, mixed>
   *   Настройки.
   */
  public function getSettings(): array {
    $defaults = [
      'min_title' => 10,
      'min_body' => 30,
      'max_links' => 2,
      'stop_words' => ['казино', 'промокод', 'заработок без вложений', 'крипто-сигналы', 'ставки на спорт'],
      'flood_limit' => 3,
      'flood_window' => 300,
      'duplicate_window' => 300,
      'topic_captcha' => TRUE,
      'rules_version' => '1',
    ];
    $config = $this->configFactory->get('astro_forum.settings');
    $values = [];
    foreach ($defaults as $key => $default) {
      $value = $config->get($key);
      $values[$key] = $value === NULL ? $default : $value;
    }
    $values['min_title'] = max(1, (int) $values['min_title']);
    $values['min_body'] = max(1, (int) $values['min_body']);
    $values['max_links'] = max(0, (int) $values['max_links']);
    $values['flood_limit'] = max(1, (int) $values['flood_limit']);
    $values['flood_window'] = max(1, (int) $values['flood_window']);
    $values['duplicate_window'] = max(0, (int) $values['duplicate_window']);
    $values['topic_captcha'] = (bool) $values['topic_captcha'];
    $values['rules_version'] = (string) $values['rules_version'];
    $stopWords = $values['stop_words'];
    if (is_string($stopWords)) {
      $stopWords = preg_split('/\R/u', $stopWords) ?: [];
    }
    $values['stop_words'] = array_values(array_filter(array_map(
      static fn($word): string => mb_strtolower(trim((string) $word), 'UTF-8'),
      (array) $stopWords
    ), static fn(string $word): bool => $word !== ''));

    return $values;
  }

  /**
   * Форум (дочерний термин) по ID или NULL, если термин не форум.
   */
  public function loadForum(int $tid): ?TermInterface {
    $term = $this->entityTypeManager->getStorage('taxonomy_term')->load($tid);

    return $term instanceof TermInterface && $this->isForum($term) ? $term : NULL;
  }

  /**
   * Является ли термин форумом (дочерним термином vocabulary forum_category).
   */
  public function isForum(TermInterface $term): bool {
    if ($term->bundle() !== 'forum_category' || !$term->hasField('parent')) {
      return FALSE;
    }

    return (int) ($term->get('parent')->target_id ?? 0) > 0;
  }

  /**
   * Категория форума (родительский термин) или NULL.
   */
  public function getCategory(TermInterface $forum): ?TermInterface {
    $parentId = (int) ($forum->get('parent')->target_id ?? 0);
    if ($parentId <= 0) {
      return NULL;
    }
    $parent = $this->entityTypeManager->getStorage('taxonomy_term')->load($parentId);

    return $parent instanceof TermInterface ? $parent : NULL;
  }

  /**
   * Список форумов: tid => название. Только дочерние термины.
   *
   * @return array<int, string>
   *   Формы.
   */
  public function getForumOptions(): array {
    $options = [];
    try {
      $terms = $this->entityTypeManager->getStorage('taxonomy_term')->loadByProperties(['vid' => 'forum_category']);
      foreach ($terms as $term) {
        if ($term instanceof TermInterface && $this->isForum($term)) {
          $options[(int) $term->id()] = (string) $term->label();
        }
      }
    }
    catch (\Throwable $e) {
      $this->logger->warning('Не удалось загрузить форумы: @message', ['@message' => $e->getMessage()]);
    }
    asort($options, SORT_NATURAL | SORT_FLAG_CASE);

    return $options;
  }

  /**
   * URL форума.
   */
  public function forumUrl(int $tid): string {
    return Url::fromRoute('astro_forum.forum', ['tid' => $tid])->toString();
  }

  /**
   * URL темы по nid.
   */
  public function topicUrl(int $nid): string {
    try {
      return Url::fromRoute('entity.node.canonical', ['node' => $nid])->toString();
    }
    catch (\Throwable $e) {
      $alias = $this->aliasManager->getAliasByPath('/node/' . $nid);
      return (string) Url::fromUserInput($alias ?: ('/node/' . $nid))->toString();
    }
  }

  /**
   * URL страницы поиска.
   */
  public function searchUrl(array $query = []): string {
    return Url::fromRoute('astro_forum.search', [], $query === [] ? [] : ['query' => $query])->toString();
  }

  /**
   * URL создания темы (с предзаполненным форумом).
   */
  public function createTopicUrl(?int $forumTid = NULL): string {
    $parameters = ['node_type' => self::BUNDLE];
    $options = [];
    if ($forumTid !== NULL && $forumTid > 0) {
      $options['query'] = ['forum' => $forumTid];
    }
    try {
      return Url::fromRoute('node.add', $parameters, $options)->toString();
    }
    catch (\Throwable $e) {
      $suffix = $forumTid ? '?forum=' . $forumTid : '';
      return Url::fromUserInput('/node/add/' . self::BUNDLE . $suffix)->toString();
    }
  }

  /**
   * URL правил форума.
   */
  public function rulesUrl(): string {
    try {
      return (string) Url::fromUserInput('/rules')->toString();
    }
    catch (\Throwable $e) {
      return base_path() . 'rules';
    }
  }

  /**
   * Данные главной страницы форума.
   *
   * @return array<string, mixed>
   *   Данные для шаблона forum-index.
   */
  public function getIndexData(): array {
    $activity = $this->collectActivity();
    $options = $this->getForumOptions();
    $terms = $options !== [] ? $this->entityTypeManager->getStorage('taxonomy_term')->loadMultiple(array_keys($options)) : [];
    $forums = [];
    foreach ($options as $tid => $label) {
      $term = $terms[$tid] ?? NULL;
      if (!$term instanceof TermInterface) {
        continue;
      }
      $forums[$tid] = $this->buildForumRow($term, $activity['forums'][$tid] ?? []);
    }

    $categories = [];
    $roots = [];
    $rootTerms = $this->entityTypeManager->getStorage('taxonomy_term')->loadByProperties(['vid' => 'forum_category']);
    foreach ($rootTerms as $term) {
      if ($term instanceof TermInterface && (int) ($term->get('parent')->target_id ?? 0) === 0) {
        $roots[(int) $term->id()] = $term;
      }
    }
    uasort($roots, static fn(TermInterface $a, TermInterface $b): int => ((int) $a->getWeight() <=> (int) $b->getWeight()) ?: strcmp((string) $a->label(), (string) $b->label()));
    foreach ($roots as $root) {
      $rootForums = [];
      foreach ($forums as $forum) {
        if ((int) $forum['parent'] === (int) $root->id()) {
          $rootForums[] = $forum;
        }
      }
      if ($rootForums === []) {
        continue;
      }
      $categories[] = [
        'tid' => (int) $root->id(),
        'title' => (string) $root->label(),
        'description' => $this->plainDescription($root),
        'forums' => $rootForums,
      ];
    }

    $guest = $this->currentUser->isAnonymous();

    return [
      'categories' => $categories,
      'stats' => $this->buildStats($activity['global']),
      'latest_topics' => $this->latestTopics(5),
      'members' => $this->membersFromMap($activity['global']['members'] ?? [], 8),
      'guest' => $guest,
      'create_url' => $guest ? NULL : $this->createTopicUrl(),
      'login_url' => $guest ? $this->loginUrl() : NULL,
      'register_url' => $guest ? $this->registerUrl() : NULL,
      'rules_url' => $this->rulesUrl(),
      'search_action' => $this->searchUrl(),
      'forum_options' => $options,
    ];
  }

  /**
   * Данные страницы форума.
   *
   * @return array<string, mixed>
   *   Данные для шаблона forum-forum.
   */
  public function getForumPageData(TermInterface $forum, string $sort, int $perPage = 20): array {
    $tid = (int) $forum->id();
    if (!in_array($sort, self::SORTS, TRUE)) {
      $sort = 'new';
    }
    $activity = $this->collectActivity();
    $row = $activity['forums'][$tid] ?? [];
    $stats = $this->buildStats([
      'topics' => (int) ($row['topics'] ?? 0),
      'posts' => (int) ($row['posts'] ?? 0),
      'last_activity' => (int) ($row['last_activity'] ?? 0),
      'members' => $row['members'] ?? [],
    ]);
    $category = $this->getCategory($forum);
    $guest = $this->currentUser->isAnonymous();

    return [
      'forum' => [
        'tid' => $tid,
        'title' => (string) $forum->label(),
        'description' => $this->plainDescription($forum),
        'url' => $this->forumUrl($tid),
      ],
      'category' => $category ? [
        'tid' => (int) $category->id(),
        'title' => (string) $category->label(),
        'url' => Url::fromRoute('astro_forum.index')->toString(),
      ] : NULL,
      'topics' => $this->getForumTopics($tid, $sort, $perPage),
      'sort' => $sort,
      'stats' => $stats,
      'members' => $this->membersFromMap($row['members'] ?? [], 12),
      'guest' => $guest,
      'create_url' => $guest ? NULL : $this->createTopicUrl($tid),
      'login_url' => $guest ? $this->loginUrl() : NULL,
      'register_url' => $guest ? $this->registerUrl() : NULL,
      'rules_url' => $this->rulesUrl(),
      'search_action' => $this->searchUrl(),
    ];
  }

  /**
   * Список тем форума для страницы форума (с пагинацией через pager).
   *
   * @return array<int, array<string, mixed>>
   *   Строки тем.
   */
  public function getForumTopics(int $tid, string $sort = 'new', int $perPage = 20): array {
    if (!$this->database->schema()->tableExists('node__field_forum_category')) {
      return [];
    }
    $query = $this->database->select('node_field_data', 'n');
    $query->fields('n', ['nid', 'title', 'created', 'uid', 'changed']);
    $query->innerJoin('node__field_forum_category', 'fc', 'fc.entity_id = n.nid AND fc.deleted = 0 AND fc.langcode = n.langcode');
    $query->condition('fc.field_forum_category_target_id', $tid);
    $query->condition('n.type', self::BUNDLE);
    $query->condition('n.status', 1);
    $query->condition('n.default_langcode', 1);

    $hasPinned = $this->database->schema()->tableExists('node__field_forum_pinned');
    if ($hasPinned) {
      $query->leftJoin('node__field_forum_pinned', 'fp', 'fp.entity_id = n.nid AND fp.deleted = 0 AND fp.langcode = n.langcode');
      $query->addField('fp', 'field_forum_pinned_value', 'pinned');
    }
    $hasClosed = $this->database->schema()->tableExists('node__field_forum_closed');
    if ($hasClosed) {
      $query->leftJoin('node__field_forum_closed', 'fcl', 'fcl.entity_id = n.nid AND fcl.deleted = 0 AND fcl.langcode = n.langcode');
      $query->addField('fcl', 'field_forum_closed_value', 'closed');
    }
    $query->leftJoin('astro_forum_topic_stats', 's', 's.nid = n.nid');
    $query->addExpression('COALESCE(s.views, 0)', 'views');
    $query->addExpression('COALESCE(s.last_activity, n.changed, n.created)', 'last_activity');

    if ($hasPinned) {
      $query->orderBy('pinned', 'DESC');
    }
    switch ($sort) {
      case 'active':
        $query->orderBy('last_activity', 'DESC');
        $query->orderBy('n.created', 'DESC');
        break;

      case 'popular':
        $query->orderBy('views', 'DESC');
        $query->orderBy('last_activity', 'DESC');
        break;

      default:
        $query->orderBy('n.created', 'DESC');
        $query->orderBy('n.nid', 'DESC');
        break;
    }

    /** @var \Drupal\Core\Database\StatementInterface $statement */
    $statement = $query->extend(PagerSelectExtender::class)->limit($perPage)->execute();
    $rows = $statement->fetchAll();
    if ($rows === []) {
      return [];
    }

    $nids = array_map(static fn($row): int => (int) $row->nid, $rows);
    $answers = $this->answerCounts($nids);
    $topics = [];
    foreach ($rows as $row) {
      $nid = (int) $row->nid;
      $created = (int) $row->created;
      $lastActivity = (int) $row->last_activity;
      $topics[] = [
        'nid' => $nid,
        'title' => (string) $row->title,
        'url' => $this->topicUrl($nid),
        'author' => $this->author((int) $row->uid),
        'created' => $created,
        'created_label' => $this->formatWhen($created),
        'created_iso' => $this->formatIso($created),
        'answers' => (int) ($answers[$nid] ?? 0),
        'views' => (int) $row->views,
        'last_activity' => $lastActivity,
        'last_activity_label' => $this->formatWhen($lastActivity),
        'pinned' => $hasPinned && !empty($row->pinned),
        'closed' => $hasClosed && !empty($row->closed),
      ];
    }

    return $topics;
  }

  /**
   * Поиск по заголовку и телу темы.
   *
   * @return array<int, array<string, mixed>>
   *   Все совпадения (по убыванию даты создания).
   */
  public function searchTopics(string $q, ?int $forumTid): array {
    $q = trim($q);
    if ($q === '' || !$this->database->schema()->tableExists('node__field_forum_category')) {
      return [];
    }
    $query = $this->database->select('node_field_data', 'n');
    $query->fields('n', ['nid', 'title', 'created', 'uid']);
    $query->innerJoin('node__field_forum_category', 'fc', 'fc.entity_id = n.nid AND fc.deleted = 0 AND fc.langcode = n.langcode');
    $query->addField('fc', 'field_forum_category_target_id', 'tid');
    $query->condition('n.type', self::BUNDLE);
    $query->condition('n.status', 1);
    $query->condition('n.default_langcode', 1);
    if ($forumTid !== NULL && $forumTid > 0) {
      $query->condition('fc.field_forum_category_target_id', $forumTid);
    }
    $query->orderBy('n.created', 'DESC');
    $query->orderBy('n.nid', 'DESC');
    $rows = $query->execute()->fetchAll();
    if ($rows === []) {
      return [];
    }

    $storage = $this->entityTypeManager->getStorage('node');
    $nodes = $storage->loadMultiple(array_map(static fn($row): int => (int) $row->nid, $rows));
    $forumOptions = $this->getForumOptions();
    $forumTerms = $forumOptions !== [] ? $this->entityTypeManager->getStorage('taxonomy_term')->loadMultiple(array_keys($forumOptions)) : [];

    $matched = [];
    foreach ($rows as $row) {
      $node = $nodes[(int) $row->nid] ?? NULL;
      if (!$node instanceof NodeInterface) {
        continue;
      }
      $title = (string) $node->label();
      $body = (string) ($node->get('field_forum_body')->value ?? '');
      $plainBody = $this->plainText($body);
      $titleMatch = mb_stripos($title, $q, 0, 'UTF-8') !== FALSE;
      $bodyMatch = mb_stripos($plainBody, $q, 0, 'UTF-8') !== FALSE;
      if (!$titleMatch && !$bodyMatch) {
        continue;
      }
      $tid = (int) $row->tid;
      $forumTerm = $forumTerms[$tid] ?? NULL;
      $matched[] = [
        'nid' => (int) $row->nid,
        'title' => $title,
        'title_html' => $this->highlight($title, $q),
        'url' => $this->topicUrl((int) $row->nid),
        'forum' => [
          'tid' => $tid,
          'title' => $forumTerm instanceof TermInterface ? (string) $forumTerm->label() : '',
          'url' => $tid > 0 ? $this->forumUrl($tid) : '',
        ],
        'author' => $this->author((int) $row->uid),
        'created' => (int) $row->created,
        'created_iso' => $this->formatIso((int) $row->created),
        'created_label' => $this->formatWhen((int) $row->created),
        'excerpt_html' => $this->buildSnippet($plainBody, $q),
        'answers' => 0,
        'views' => 0,
      ];
    }
    if ($matched === []) {
      return [];
    }

    $nids = array_map(static fn(array $item): int => (int) $item['nid'], $matched);
    $answers = $this->answerCounts($nids);
    $views = $this->viewsMap($nids);
    foreach ($matched as &$item) {
      $item['answers'] = (int) ($answers[$item['nid']] ?? 0);
      $item['views'] = (int) ($views[$item['nid']] ?? 0);
    }
    unset($item);

    return $matched;
  }

  /**
   * Контекст темы для шаблона node--forum-topic.
   *
   * @return array<string, mixed>
   *   Переменные темы.
   */
  public function getTopicContext(NodeInterface $node): array {
    $nid = (int) $node->id();
    $account = $this->currentUser;
    $isModerator = $account->hasPermission('moderate forum');
    $canModerateComments = $isModerator || $account->hasPermission('administer comments') || $account->hasPermission('moderate comments');
    $isAuthenticated = $account->isAuthenticated();
    $published = $node->isPublished();

    $forumTerm = NULL;
    if ($node->hasField(self::FIELD_FORUM) && !$node->get(self::FIELD_FORUM)->isEmpty()) {
      $entity = $node->get(self::FIELD_FORUM)->entity;
      if ($entity instanceof TermInterface && $this->isForum($entity)) {
        $forumTerm = $entity;
      }
    }
    $category = $forumTerm ? $this->getCategory($forumTerm) : NULL;
    $pinned = $node->hasField(self::FIELD_PINNED) && !empty($node->get(self::FIELD_PINNED)->value);
    $closed = $node->hasField(self::FIELD_CLOSED) && !empty($node->get(self::FIELD_CLOSED)->value);
    $stats = $this->getTopicStats($nid);
    $answers = $this->answerCounts([$nid])[$nid] ?? 0;

    $reportUrl = NULL;
    if ($isAuthenticated && $published && $account->hasPermission('report forum topics') && (int) $node->getOwnerId() !== (int) $account->id() && $this->routeExists('astro_moderation.report_forum_topic')) {
      $reportUrl = Url::fromRoute('astro_moderation.report_forum_topic', ['node' => $nid])->toString();
    }
    $editUrl = NULL;
    if ($node->access('update', $account)) {
      try {
        $editUrl = Url::fromRoute('entity.node.edit_form', ['node' => $nid])->toString();
      }
      catch (\Throwable $e) {
        $editUrl = NULL;
      }
    }
    $moveUrl = $isModerator && $this->routeExists('astro_forum.topic_move') ? Url::fromRoute('astro_forum.topic_move', ['node' => $nid])->toString() : NULL;

    $actions = [];
    if ($isModerator) {
      $actions[] = [
        'key' => $pinned ? 'unpin' : 'pin',
        'label' => $pinned ? 'Открепить' : 'Закрепить',
        'url' => $this->topicActionUrl($nid, $pinned ? 'unpin' : 'pin'),
        'class' => 'ast-btn--secondary',
      ];
      $actions[] = [
        'key' => $closed ? 'open' : 'close',
        'label' => $closed ? 'Открыть' : 'Закрыть',
        'url' => $this->topicActionUrl($nid, $closed ? 'open' : 'close'),
        'class' => 'ast-btn--secondary',
      ];
      $actions[] = [
        'key' => $published ? 'delete' : 'restore',
        'label' => $published ? 'Скрыть тему' : 'Восстановить тему',
        'url' => $this->topicActionUrl($nid, $published ? 'delete' : 'restore'),
        'class' => $published ? 'ast-btn--danger' : 'ast-btn--primary',
      ];
    }

    $blockUrl = NULL;
    $authorUid = (int) $node->getOwnerId();
    if ($isModerator && $authorUid > 0 && $authorUid !== (int) $account->id() && $this->routeExists('astro_moderation.block_user') && $this->canBlockUser($authorUid)) {
      $blockUrl = Url::fromRoute('astro_moderation.block_user', ['user' => $authorUid], ['query' => ['source' => 'forum']])->toString();
    }

    $loginUrl = $this->loginUrl();
    $registerUrl = $this->registerUrl();

    return [
      'forum' => $forumTerm ? [
        'tid' => (int) $forumTerm->id(),
        'title' => (string) $forumTerm->label(),
        'url' => $this->forumUrl((int) $forumTerm->id()),
      ] : NULL,
      'category' => $category ? [
        'tid' => (int) $category->id(),
        'title' => (string) $category->label(),
        'url' => Url::fromRoute('astro_forum.index')->toString(),
      ] : NULL,
      'is_pinned' => $pinned,
      'is_closed' => $closed,
      'is_hidden' => !$published,
      'views' => (int) $stats['views'],
      'answers_count' => (int) $answers,
      'images' => $this->collectImages($node, self::FIELD_TOPIC_IMAGES),
      'mod_actions' => $actions,
      'report_url' => $reportUrl,
      'edit_url' => $editUrl,
      'move_url' => $moveUrl,
      'block_url' => $blockUrl,
      'reports_url' => $isModerator && $this->routeExists('astro_moderation.forum_reports') ? Url::fromRoute('astro_moderation.forum_reports')->toString() : NULL,
      'log_url' => $isModerator && $this->routeExists('astro_moderation.log') ? Url::fromRoute('astro_moderation.log')->toString() : NULL,
      'can_post' => $isAuthenticated && $account->hasPermission('post comments'),
      'can_moderate_comments' => $canModerateComments,
      'is_moderator' => $isModerator,
      'is_guest' => !$isAuthenticated,
      'is_owner' => $isAuthenticated && (int) $node->getOwnerId() === (int) $account->id(),
      'rules_url' => $this->rulesUrl(),
      'login_url' => $loginUrl,
      'register_url' => $registerUrl,
      'author' => $this->author((int) $node->getOwnerId()),
      'created' => (int) $node->getCreatedTime(),
      'created_label' => $this->formatDateTime((int) $node->getCreatedTime()),
      'created_when' => $this->formatWhen((int) $node->getCreatedTime()),
      'created_iso' => $this->formatIso((int) $node->getCreatedTime()),
    ];
  }

  /**
   * Изображения поля (темы или ответа).
   *
   * @return array<int, array{src: string, full: string, alt: string, width: int, height: int}>
   *   Список изображений.
   */
  public function collectImages(NodeInterface|CommentInterface $entity, string $fieldName): array {
    if (!$entity->hasField($fieldName) || $entity->get($fieldName)->isEmpty()) {
      return [];
    }
    $items = [];
    foreach ($entity->get($fieldName) as $item) {
      $file = $item->entity ?? NULL;
      if (!$file instanceof FileInterface) {
        continue;
      }
      $uri = $file->getFileUri();
      try {
        $url = $this->fileUrlGenerator->generateString($uri);
      }
      catch (\Throwable $e) {
        continue;
      }
      if ($url === '') {
        continue;
      }
      $alt = trim((string) ($item->alt ?? ''));
      if ($alt === '') {
        $alt = $fieldName === self::FIELD_TOPIC_IMAGES ? 'Изображение к теме' : 'Изображение к ответу';
      }
      $items[] = [
        'src' => $url,
        'full' => $url,
        'alt' => $alt,
        'width' => (int) ($item->width ?? 0),
        'height' => (int) ($item->height ?? 0),
      ];
    }

    return $items;
  }

  /**
   * Увеличивает счётчик просмотров темы (или возвращает текущий).
   */
  public function registerView(NodeInterface $node, bool $increment): int {
    $nid = (int) $node->id();
    if ($nid <= 0) {
      return 0;
    }
    if (!$increment) {
      return (int) ($this->getTopicStats($nid)['views'] ?? 0);
    }
    try {
      $affected = $this->database->update('astro_forum_topic_stats')
        ->expression('views', 'views + 1')
        ->condition('nid', $nid)
        ->execute();
      if ((int) $affected === 0) {
        $this->database->insert('astro_forum_topic_stats')
          ->fields([
            'nid' => $nid,
            'views' => 1,
            'last_activity' => max((int) $node->getCreatedTime(), (int) $node->getChangedTime()),
          ])
          ->execute();
      }
    }
    catch (\Throwable $e) {
      // Параллельный первый просмотр мог вставить строку - пробуем ещё раз.
      try {
        $this->database->update('astro_forum_topic_stats')
          ->expression('views', 'views + 1')
          ->condition('nid', $nid)
          ->execute();
      }
      catch (\Throwable $e2) {
        $this->logger->warning('Не удалось увеличить просмотры темы @nid: @message', ['@nid' => $nid, '@message' => $e2->getMessage()]);
      }
    }

    return (int) ($this->getTopicStats($nid)['views'] ?? 0);
  }

  /**
   * Создаёт строку статистики темы, если её ещё нет.
   */
  public function ensureStats(int $nid, int $created): void {
    if ($nid <= 0) {
      return;
    }
    try {
      $exists = $this->database->select('astro_forum_topic_stats', 's')
        ->fields('s', ['nid'])
        ->condition('nid', $nid)
        ->execute()
        ->fetchField();
      if ($exists === FALSE) {
        $this->database->insert('astro_forum_topic_stats')
          ->fields(['nid' => $nid, 'views' => 0, 'last_activity' => $created])
          ->execute();
      }
      else {
        $this->touchActivity($nid, $created);
      }
    }
    catch (\Throwable $e) {
      $this->logger->warning('Не удалось создать статистику темы @nid: @message', ['@nid' => $nid, '@message' => $e->getMessage()]);
    }
  }

  /**
   * Обновляет последнюю активность темы (не уменьшая значение).
   */
  public function touchActivity(int $nid, int $timestamp): void {
    if ($nid <= 0 || $timestamp <= 0) {
      return;
    }
    try {
      $existing = $this->database->select('astro_forum_topic_stats', 's')
        ->fields('s', ['last_activity'])
        ->condition('nid', $nid)
        ->execute()
        ->fetchField();
      if ($existing === FALSE) {
        $this->database->insert('astro_forum_topic_stats')
          ->fields(['nid' => $nid, 'views' => 0, 'last_activity' => $timestamp])
          ->execute();
      }
      elseif ((int) $existing < $timestamp) {
        $this->database->update('astro_forum_topic_stats')
          ->fields(['last_activity' => $timestamp])
          ->condition('nid', $nid)
          ->execute();
      }
    }
    catch (\Throwable $e) {
      $this->logger->warning('Не удалось обновить активность темы @nid: @message', ['@nid' => $nid, '@message' => $e->getMessage()]);
    }
  }

  /**
   * Статистика темы.
   *
   * @return array{views: int, last_activity: int}
   *   Просмотры и последняя активность.
   */
  public function getTopicStats(int $nid): array {
    try {
      $row = $this->database->select('astro_forum_topic_stats', 's')
        ->fields('s', ['views', 'last_activity'])
        ->condition('nid', $nid)
        ->execute()
        ->fetchObject();
      if ($row) {
        return ['views' => (int) $row->views, 'last_activity' => (int) $row->last_activity];
      }
    }
    catch (\Throwable $e) {
      // Таблица могла ещё не создаться при обновлении модуля.
    }

    return ['views' => 0, 'last_activity' => 0];
  }

  /**
   * Запись действия модератора в журнал (astro_moderation_log или dblog).
   */
  public function logAction(string $action, int $nid, string $reason = ''): void {
    try {
      if ($this->moduleHandler->moduleExists('astro_moderation') && $this->entityTypeManager->hasDefinition('moderation_log')) {
        $storage = $this->entityTypeManager->getStorage('moderation_log');
        $log = $storage->create([
          'uid' => (int) $this->currentUser->id(),
          'action' => $action,
          'target_type' => 'forum_topic',
          'target_id' => $nid,
          'reason' => $reason,
        ]);
        $log->save();
        return;
      }
    }
    catch (\Throwable $e) {
      $this->logger->warning('Не удалось записать действие @action в журнал модерации: @message', ['@action' => $action, '@message' => $e->getMessage()]);
    }
    $this->logger->notice('Форум: действие @action над темой @nid. @reason', [
      '@action' => $action,
      '@nid' => $nid,
      '@reason' => $reason,
    ]);
  }

  /**
   * Уведомляет автора темы о новом ответе (in-site, astro_notify).
   *
   * Подписки, ответы на комментарии и упоминания уже обрабатывает
   * astro_community; здесь только случай «автор темы не получил уведомление
   * другим путём».
   */
  public function notifyTopicAuthor(CommentInterface $comment): void {
    if (!$comment->isPublished()) {
      return;
    }
    $node = $comment->getCommentedEntity();
    if (!$node instanceof NodeInterface || $node->bundle() !== self::BUNDLE || !$node->isPublished()) {
      return;
    }
    if (!$this->moduleHandler->moduleExists('astro_notify') || !\Drupal::hasService('astro_notify.manager')) {
      return;
    }
    $authorUid = (int) $node->getOwnerId();
    $commentUid = (int) $comment->getOwnerId();
    if ($authorUid <= 0 || $authorUid === $commentUid) {
      return;
    }
    $nid = (int) $node->id();
    $cid = (int) $comment->id();

    // Не дублируем уведомления astro_community.
    if (\Drupal::hasService('astro_community.manager')) {
      $community = \Drupal::service('astro_community.manager');
      if (method_exists($community, 'isNotificationEnabled') && !$community->isNotificationEnabled($authorUid, 'replies')) {
        return;
      }
      $parent = $comment->getParentComment();
      if ($parent instanceof CommentInterface && (int) $parent->getOwnerId() === $authorUid) {
        return;
      }
      if (method_exists($community, 'isSubscribed') && $community->isSubscribed($nid, $authorUid)
        && (!method_exists($community, 'isNotificationEnabled') || $community->isNotificationEnabled($authorUid, 'subscriptions'))) {
        return;
      }
      $bodyRaw = (string) ($comment->get('comment_body')->value ?? '');
      if (str_contains($bodyRaw, '@') && \Drupal::hasService('astro_community.mentions')) {
        try {
          $mentions = \Drupal::service('astro_community.mentions');
          if (method_exists($mentions, 'extractUserIds')
            && (!method_exists($community, 'isNotificationEnabled') || $community->isNotificationEnabled($authorUid, 'mentions'))
            && in_array($authorUid, $mentions->extractUserIds($bodyRaw), TRUE)) {
            return;
          }
        }
        catch (\Throwable $e) {
          // Проверка упоминаний не критична.
        }
      }
    }

    $recipient = $this->entityTypeManager->getStorage('user')->load($authorUid);
    if (!$recipient instanceof UserInterface || !$recipient->isActive()) {
      return;
    }
    $excerpt = $this->plainText((string) ($comment->get('comment_body')->value ?? ''));
    if (mb_strlen($excerpt, 'UTF-8') > 160) {
      $excerpt = rtrim(mb_substr($excerpt, 0, 157, 'UTF-8')) . '…';
    }
    $commenter = $this->author($commentUid)['name'];
    $title = 'Новый ответ в вашей теме';
    $body = sprintf('%s ответил(а) в теме «%s»: %s', $commenter, (string) $node->label(), $excerpt);
    $link = '/node/' . $nid . '#comment-' . $cid;
    try {
      \Drupal::service('astro_notify.manager')->create($authorUid, 'forum', $title, $body, $link);
    }
    catch (\Throwable $e) {
      $this->logger->warning('Не удалось уведомить автора темы @nid: @message', ['@nid' => $nid, '@message' => $e->getMessage()]);
    }
  }

  /**
   * Относительная дата по-русски («2 часа назад», «12 минут назад»).
   */
  public function formatWhen(int $timestamp): string {
    if ($timestamp <= 0) {
      return '';
    }
    $now = $this->time->getCurrentTime();
    $diff = max(0, $now - $timestamp);
    if ($diff < 60) {
      return 'только что';
    }
    if ($diff < 3600) {
      $n = max(1, (int) floor($diff / 60));
      return $n . ' ' . $this->plural($n, 'минуту', 'минуты', 'минут') . ' назад';
    }
    if ($diff < 86400) {
      $n = max(1, (int) floor($diff / 3600));
      return $n . ' ' . $this->plural($n, 'час', 'часа', 'часов') . ' назад';
    }
    if ($diff < 7 * 86400) {
      $n = max(1, (int) floor($diff / 86400));
      return $n . ' ' . $this->plural($n, 'день', 'дня', 'дней') . ' назад';
    }

    return $this->dateFormatter->format($timestamp, 'custom', 'd.m.Y');
  }

  /**
   * Дата и время по-русски.
   */
  public function formatDateTime(int $timestamp): string {
    if ($timestamp <= 0) {
      return '';
    }
    try {
      return (string) $this->dateFormatter->format($timestamp, 'astro_date_datetime');
    }
    catch (\Throwable $e) {
      return (string) $this->dateFormatter->format($timestamp, 'custom', 'd.m.Y H:i');
    }
  }

  /**
   * ISO-дата для атрибута datetime.
   */
  public function formatIso(int $timestamp): string {
    return $timestamp > 0 ? (string) $this->dateFormatter->format($timestamp, 'custom', 'c') : '';
  }

  /**
   * URL входа для гостя.
   */
  public function loginUrl(): string {
    try {
      return Url::fromRoute('user.login')->toString();
    }
    catch (\Throwable $e) {
      return Url::fromUserInput('/user/login')->toString();
    }
  }

  /**
   * URL регистрации для гостя.
   */
  public function registerUrl(): string {
    try {
      return Url::fromRoute('user.register')->toString();
    }
    catch (\Throwable $e) {
      return Url::fromUserInput('/user/register')->toString();
    }
  }

  /**
   * Текст без HTML в одну строку.
   */
  public function plainText(string $html): string {
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

    return trim($text);
  }

  /**
   * Подсветка совпадений в безопасно экранированном тексте.
   */
  public function highlight(string $text, string $query): Markup {
    $escaped = Html::escape($text);
    $escapedQuery = Html::escape($query);
    if ($escapedQuery === '') {
      return Markup::create($escaped);
    }
    $result = preg_replace('/' . preg_quote($escapedQuery, '/') . '/iu', '<mark class="ast-forum-mark">$0</mark>', $escaped);

    return Markup::create($result ?? $escaped);
  }

  /**
   * Число ответов для набора тем.
   *
   * @return array<int, int>
   *   nid => число опубликованных ответов.
   */
  public function answerCounts(array $nids): array {
    $nids = array_values(array_filter(array_map('intval', $nids)));
    if ($nids === []) {
      return [];
    }
    try {
      $query = $this->database->select('comment_field_data', 'c');
      $query->addField('c', 'entity_id', 'nid');
      $query->addExpression('COUNT(c.cid)', 'cnt');
      $query->condition('c.entity_type', 'node');
      $query->condition('c.entity_id', $nids, 'IN');
      $query->condition('c.comment_type', 'comment');
      $query->condition('c.field_name', self::COMMENT_FIELD);
      $query->condition('c.status', 1);
      $query->groupBy('c.entity_id');
      $counts = $query->execute()->fetchAllKeyed();
    }
    catch (\Throwable $e) {
      return [];
    }
    $result = [];
    foreach ($counts as $nid => $count) {
      $result[(int) $nid] = (int) $count;
    }

    return $result;
  }

  /**
   * Просмотры для набора тем.
   *
   * @return array<int, int>
   *   nid => просмотры.
   */
  private function viewsMap(array $nids): array {
    $nids = array_values(array_filter(array_map('intval', $nids)));
    if ($nids === [] || !$this->database->schema()->tableExists('astro_forum_topic_stats')) {
      return [];
    }
    try {
      $rows = $this->database->select('astro_forum_topic_stats', 's')
        ->fields('s', ['nid', 'views'])
        ->condition('nid', $nids, 'IN')
        ->execute()
        ->fetchAllKeyed();
    }
    catch (\Throwable $e) {
      return [];
    }
    $result = [];
    foreach ($rows as $nid => $views) {
      $result[(int) $nid] = (int) $views;
    }

    return $result;
  }

  /**
   * Последние темы для сайдбара.
   *
   * @return array<int, array<string, mixed>>
   *   Темы.
   */
  public function latestTopics(int $limit = 5): array {
    if (!$this->database->schema()->tableExists('node__field_forum_category')) {
      return [];
    }
    $query = $this->database->select('node_field_data', 'n');
    $query->fields('n', ['nid', 'title', 'created', 'uid']);
    $query->innerJoin('node__field_forum_category', 'fc', 'fc.entity_id = n.nid AND fc.deleted = 0 AND fc.langcode = n.langcode');
    $query->addField('fc', 'field_forum_category_target_id', 'tid');
    $query->condition('n.type', self::BUNDLE);
    $query->condition('n.status', 1);
    $query->condition('n.default_langcode', 1);
    $query->orderBy('n.created', 'DESC');
    $query->orderBy('n.nid', 'DESC');
    $query->range(0, $limit);
    $rows = $query->execute()->fetchAll();
    if ($rows === []) {
      return [];
    }
    $forumOptions = $this->getForumOptions();
    $terms = $forumOptions !== [] ? $this->entityTypeManager->getStorage('taxonomy_term')->loadMultiple(array_keys($forumOptions)) : [];
    $items = [];
    foreach ($rows as $row) {
      $tid = (int) $row->tid;
      $term = $terms[$tid] ?? NULL;
      $nid = (int) $row->nid;
      $items[] = [
        'nid' => $nid,
        'title' => (string) $row->title,
        'url' => $this->topicUrl($nid),
        'forum' => [
          'tid' => $tid,
          'title' => $term instanceof TermInterface ? (string) $term->label() : '',
          'url' => $tid > 0 ? $this->forumUrl($tid) : '',
        ],
        'author' => $this->author((int) $row->uid),
        'created' => (int) $row->created,
        'created_label' => $this->formatWhen((int) $row->created),
      ];
    }

    return $items;
  }

  /**
   * Собирает агрегированную активность по форумам и участникам.
   *
   * @return array{forums: array<int, array<string, mixed>>, global: array<string, mixed>}
   *   Активность.
   */
  private function collectActivity(): array {
    $empty = [
      'forums' => [],
      'global' => ['topics' => 0, 'posts' => 0, 'last_activity' => 0, 'members' => []],
    ];
    if (!$this->database->schema()->tableExists('node__field_forum_category') || !$this->database->schema()->tableExists('comment_field_data')) {
      return $empty;
    }

    try {
      $topics = $this->database->select('node_field_data', 'n');
      $topics->fields('n', ['nid', 'title', 'created', 'uid']);
      $topics->innerJoin('node__field_forum_category', 'fc', 'fc.entity_id = n.nid AND fc.deleted = 0 AND fc.langcode = n.langcode');
      $topics->addField('fc', 'field_forum_category_target_id', 'tid');
      $topics = $topics
        ->condition('n.type', self::BUNDLE)
        ->condition('n.status', 1)
        ->condition('n.default_langcode', 1)
        ->orderBy('n.created', 'ASC')
        ->execute()
        ->fetchAll();

      $comments = $this->database->select('comment_field_data', 'c');
      $comments->fields('c', ['cid', 'entity_id', 'uid', 'created']);
      $comments->innerJoin('node_field_data', 'n', 'n.nid = c.entity_id');
      $comments->innerJoin('node__field_forum_category', 'fc', 'fc.entity_id = n.nid AND fc.deleted = 0 AND fc.langcode = n.langcode');
      $comments->addField('fc', 'field_forum_category_target_id', 'tid');
      $comments = $comments
        ->condition('c.entity_type', 'node')
        ->condition('c.comment_type', 'comment')
        ->condition('c.field_name', self::COMMENT_FIELD)
        ->condition('c.status', 1)
        ->condition('n.type', self::BUNDLE)
        ->condition('n.status', 1)
        ->condition('n.default_langcode', 1)
        ->orderBy('c.created', 'ASC')
        ->execute()
        ->fetchAll();
    }
    catch (\Throwable $e) {
      $this->logger->warning('Не удалось собрать статистику форума: @message', ['@message' => $e->getMessage()]);
      return $empty;
    }

    $forums = [];
    $global = ['topics' => 0, 'posts' => 0, 'last_activity' => 0, 'members' => []];
    $ensure = static function (array &$bucket, int $tid): void {
      if (!isset($bucket[$tid])) {
        $bucket[$tid] = [
          'topics' => 0,
          'posts' => 0,
          'last_activity' => 0,
          'last_topic' => NULL,
          'last_reply' => NULL,
          'members' => [],
        ];
      }
    };
    foreach ($topics as $row) {
      $tid = (int) $row->tid;
      $nid = (int) $row->nid;
      $created = (int) $row->created;
      $uid = (int) $row->uid;
      $ensure($forums, $tid);
      $forums[$tid]['topics']++;
      $forums[$tid]['last_activity'] = max($forums[$tid]['last_activity'], $created);
      if ($uid > 0) {
        $forums[$tid]['members'][$uid] = ($forums[$tid]['members'][$uid] ?? 0) + 1;
      }
      if ($forums[$tid]['last_topic'] === NULL || $created >= $forums[$tid]['last_topic']['created']) {
        $forums[$tid]['last_topic'] = ['nid' => $nid, 'title' => (string) $row->title, 'created' => $created, 'uid' => $uid];
      }
      $global['topics']++;
      $global['last_activity'] = max($global['last_activity'], $created);
      if ($uid > 0) {
        $global['members'][$uid] = ($global['members'][$uid] ?? 0) + 1;
      }
    }
    foreach ($comments as $row) {
      $tid = (int) $row->tid;
      $created = (int) $row->created;
      $uid = (int) $row->uid;
      $ensure($forums, $tid);
      $forums[$tid]['posts']++;
      $forums[$tid]['last_activity'] = max($forums[$tid]['last_activity'], $created);
      if ($uid > 0) {
        $forums[$tid]['members'][$uid] = ($forums[$tid]['members'][$uid] ?? 0) + 1;
      }
      if ($forums[$tid]['last_reply'] === NULL || $created >= $forums[$tid]['last_reply']['created']) {
        $forums[$tid]['last_reply'] = ['created' => $created, 'uid' => $uid];
      }
      $global['posts']++;
      $global['last_activity'] = max($global['last_activity'], $created);
      if ($uid > 0) {
        $global['members'][$uid] = ($global['members'][$uid] ?? 0) + 1;
      }
    }

    return ['forums' => $forums, 'global' => $global];
  }

  /**
   * Строка форума для главной страницы форума.
   *
   * @param array<string, mixed> $row
   *   Агрегированные данные форума.
   *
   * @return array<string, mixed>
   *   Данные форума.
   */
  private function buildForumRow(TermInterface $term, array $row): array {
    $tid = (int) $term->id();
    $lastTopic = NULL;
    if (!empty($row['last_topic'])) {
      $lt = $row['last_topic'];
      $lastTopic = [
        'nid' => (int) $lt['nid'],
        'title' => (string) $lt['title'],
        'url' => $this->topicUrl((int) $lt['nid']),
        'author' => $this->author((int) $lt['uid']),
        'created' => (int) $lt['created'],
        'created_label' => $this->formatWhen((int) $lt['created']),
      ];
    }
    $lastReply = NULL;
    if (!empty($row['last_reply'])) {
      $lr = $row['last_reply'];
      $lastReply = [
        'author' => $this->author((int) $lr['uid']),
        'created' => (int) $lr['created'],
        'created_label' => $this->formatWhen((int) $lr['created']),
      ];
    }
    $lastActivity = (int) ($row['last_activity'] ?? 0);

    return [
      'tid' => $tid,
      'title' => (string) $term->label(),
      'url' => $this->forumUrl($tid),
      'description' => $this->plainDescription($term),
      'parent' => (int) ($term->get('parent')->target_id ?? 0),
      'topics_count' => (int) ($row['topics'] ?? 0),
      'posts_count' => (int) ($row['posts'] ?? 0),
      'members_count' => count($row['members'] ?? []),
      'last_activity' => $lastActivity,
      'last_activity_label' => $lastActivity > 0 ? $this->formatWhen($lastActivity) : '',
      'last_topic' => $lastTopic,
      'last_reply' => $lastReply,
    ];
  }

  /**
   * Блок статистики.
   *
   * @param array<string, mixed> $data
   *   topics/posts/last_activity/members.
   *
   * @return array<string, mixed>
   *   Статистика.
   */
  private function buildStats(array $data): array {
    $lastActivity = (int) ($data['last_activity'] ?? 0);

    return [
      'topics' => (int) ($data['topics'] ?? 0),
      'posts' => (int) ($data['posts'] ?? 0),
      'members' => count($data['members'] ?? []),
      'last_activity' => $lastActivity,
      'last_activity_label' => $lastActivity > 0 ? $this->formatWhen($lastActivity) : '',
    ];
  }

  /**
   * Участники из карты uid => число сообщений.
   *
   * @param array<int, int> $map
   *   UID => число сообщений.
   *
   * @return array<int, array<string, mixed>>
   *   Участники.
   */
  private function membersFromMap(array $map, int $limit): array {
    $map = array_filter($map, static fn($uid): bool => (int) $uid > 0, ARRAY_FILTER_USE_KEY);
    if ($map === []) {
      return [];
    }
    arsort($map);
    $map = array_slice($map, 0, $limit, TRUE);
    $users = $this->entityTypeManager->getStorage('user')->loadMultiple(array_keys($map));
    $members = [];
    foreach ($map as $uid => $count) {
      $user = $users[(int) $uid] ?? NULL;
      if (!$user instanceof UserInterface) {
        continue;
      }
      $author = $this->authorFromUser($user);
      $members[] = [
        'uid' => (int) $uid,
        'name' => $author['name'],
        'url' => $author['url'],
        'initial' => $author['initial'],
        'count' => (int) $count,
      ];
    }

    return $members;
  }

  /**
   * Описание термина простым текстом.
   */
  private function plainDescription(TermInterface $term): string {
    if (!$term->hasField('description') || $term->get('description')->isEmpty()) {
      return '';
    }

    return $this->plainText((string) $term->getDescription());
  }

  /**
   * Сведения об авторе по uid.
   *
   * @return array{id: int, name: string, url: string|null, initial: string}
   *   Автор.
   */
  private function author(int $uid): array {
    if (isset($this->authorCache[$uid])) {
      return $this->authorCache[$uid];
    }
    $name = $uid > 0 ? 'Пользователь удалён' : 'Гость';
    $url = NULL;
    if ($uid > 0) {
      $user = $this->entityTypeManager->getStorage('user')->load($uid);
      if ($user instanceof UserInterface) {
        return $this->authorCache[$uid] = $this->authorFromUser($user);
      }
    }
    $initial = $name !== '' ? mb_strtoupper(mb_substr($name, 0, 1, 'UTF-8'), 'UTF-8') : 'Ч';

    return $this->authorCache[$uid] = ['id' => $uid, 'name' => $name, 'url' => $url, 'initial' => $initial];
  }

  /**
   * Сведения об авторе по сущности пользователя.
   *
   * @return array{id: int, name: string, url: string|null, initial: string}
   *   Автор.
   */
  private function authorFromUser(UserInterface $user): array {
    $uid = (int) $user->id();
    $name = trim((string) $user->getDisplayName());
    if ($name === '') {
      $name = trim((string) $user->getAccountName());
    }
    if ($name === '') {
      $name = 'Читатель';
    }
    $url = NULL;
    if ($uid > 0 && $user->isActive()) {
      try {
        $url = Url::fromRoute('entity.user.canonical', ['user' => $uid])->toString();
      }
      catch (\Throwable $e) {
        $url = NULL;
      }
    }
    if (isset($this->authorCache[$uid])) {
      return $this->authorCache[$uid];
    }

    return $this->authorCache[$uid] = [
      'id' => $uid,
      'name' => $name,
      'url' => $url,
      'initial' => mb_strtoupper(mb_substr($name, 0, 1, 'UTF-8'), 'UTF-8'),
    ];
  }

  /**
   * Склонение существительного по числу.
   */
  private function plural(int $n, string $one, string $few, string $many): string {
    $mod10 = $n % 10;
    $mod100 = $n % 100;
    if ($mod10 === 1 && $mod100 !== 11) {
      return $one;
    }
    if ($mod10 >= 2 && $mod10 <= 4 && ($mod100 < 12 || $mod100 > 14)) {
      return $few;
    }

    return $many;
  }

  /**
   * Фрагмент текста с подсветкой совпадения.
   */
  private function buildSnippet(string $text, string $query): Markup {
    $text = trim($text);
    if ($text === '') {
      return Markup::create('');
    }
    $pos = mb_stripos($text, $query, 0, 'UTF-8');
    if ($pos === FALSE) {
      $pos = 0;
    }
    $total = mb_strlen($text, 'UTF-8');
    $start = max(0, $pos - 70);
    $length = 190;
    $snippet = mb_substr($text, $start, $length, 'UTF-8');
    if ($start > 0) {
      $snippet = '…' . $snippet;
    }
    if ($start + $length < $total) {
      $snippet .= '…';
    }

    return $this->highlight($snippet, $query);
  }

  /**
   * URL действия модератора (CSRF-токен добавляет RouteProcessorCsrf).
   */
  private function topicActionUrl(int $nid, string $action): string {
    return Url::fromRoute('astro_forum.topic_action', ['node' => $nid, 'action' => $action])->toString();
  }

  /**
   * Есть ли маршрут (модуль модерации может быть отключён).
   */
  private function routeExists(string $routeName): bool {
    try {
      \Drupal::service('router.route_provider')->getRouteByName($routeName);

      return TRUE;
    }
    catch (\Throwable $e) {
      return FALSE;
    }
  }

  /**
   * Можно ли заблокировать автора (проверка через astro_moderation).
   */
  private function canBlockUser(int $uid): bool {
    if ($uid <= 0) {
      return FALSE;
    }
    try {
      if (\Drupal::hasService('astro_moderation.manager')) {
        $manager = \Drupal::service('astro_moderation.manager');
        if (method_exists($manager, 'canBlockUser')) {
          return (bool) $manager->canBlockUser($uid);
        }
      }
      $user = $this->entityTypeManager->getStorage('user')->load($uid);
      if (!$user instanceof UserInterface) {
        return FALSE;
      }

      return $user->isActive() && !$user->hasRole('administrator') && $uid !== (int) $this->currentUser->id();
    }
    catch (\Throwable $e) {
      return FALSE;
    }
  }

}
