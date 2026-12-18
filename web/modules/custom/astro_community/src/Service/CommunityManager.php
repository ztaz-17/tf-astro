<?php

declare(strict_types=1);

namespace Drupal\astro_community\Service;

use Drupal\comment\CommentInterface;
use Drupal\Component\Utility\Html;
use Drupal\Component\Utility\Unicode;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Drupal\user\UserDataInterface;
use Drupal\user\UserInterface;
use Psr\Log\LoggerInterface;

/**
 * Общая логика сообщества: лайки, подписки, мягкое удаление, антиспам.
 */
final class CommunityManager {

  /**
   * Имя события флуда для комментариев.
   */
  public const FLOOD_NAME = 'astro_community_comment';

  /**
   * Максимальная длина комментария (знаков).
   */
  public const MAX_LENGTH = 5000;

  /**
   * Модуль и ключ хранения настроек уведомлений в user.data.
   */
  public const USER_DATA_MODULE = 'astro_community';
  public const USER_DATA_KEY = 'notifications';

  /**
   * Настройки уведомлений по умолчанию: всё включено.
   */
  private const NOTIFICATION_DEFAULTS = [
    'replies' => TRUE,
    'mentions' => TRUE,
    'subscriptions' => TRUE,
  ];

  /**
   * Кэш признака мягкого удаления в рамках запроса.
   *
   * @var array<int, bool>
   */
  private array $deletedCache = [];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly Connection $database,
    private readonly TimeInterface $time,
    private readonly DateFormatterInterface $dateFormatter,
    private readonly TranslationInterface $translation,
    private readonly MentionResolver $mentionResolver,
    private readonly LoggerInterface $logger,
    private readonly FloodInterface $flood,
    private readonly UserDataInterface $userData,
  ) {}

  /**
   * Значение настройки сообщества.
   */
  public function getSetting(string $key, mixed $default = NULL): mixed {
    $value = $this->configFactory->get('astro_community.settings')->get($key);

    return $value ?? $default;
  }

  /**
   * Окно редактирования и удаления, секунд.
   */
  public function getEditWindow(): int {
    return max(0, (int) $this->getSetting('edit_window', 900));
  }

  /**
   * Минимальная длина комментария.
   */
  public function getMinLength(): int {
    return max(1, (int) $this->getSetting('min_length', 10));
  }

  /**
   * Максимум ссылок в комментарии.
   */
  public function getMaxLinks(): int {
    return max(0, (int) $this->getSetting('max_links', 2));
  }

  /**
   * Список стоп-слов.
   *
   * @return string[]
   *   Непустые слова и фразы в нижнем регистре.
   */
  public function getStopWords(): array {
    $raw = $this->getSetting('stop_words', []);
    if (is_string($raw)) {
      $raw = preg_split('/[\r\n,]+/u', $raw) ?: [];
    }
    if (!is_array($raw)) {
      return [];
    }
    $words = [];
    foreach ($raw as $word) {
      $word = mb_strtolower(trim((string) $word));
      if ($word !== '') {
        $words[] = $word;
      }
    }

    return array_values(array_unique($words));
  }

  /**
   * Лимит комментариев за окно флуда.
   */
  public function getFloodLimit(): int {
    return max(1, (int) $this->getSetting('flood_limit', 3));
  }

  /**
   * Окно флуда, секунд.
   */
  public function getFloodWindow(): int {
    return max(1, (int) $this->getSetting('flood_window', 300));
  }

  /**
   * Окно повторов, секунд.
   */
  public function getDuplicateWindow(): int {
    return max(0, (int) $this->getSetting('duplicate_window', 300));
  }

  /**
   * Включена ли премодерация новых комментариев.
   */
  public function isPremoderationEnabled(): bool {
    return (bool) $this->getSetting('premoderate_new', TRUE);
  }

  /**
   * Сортировка по умолчанию: new или old.
   */
  public function getDefaultSort(): string {
    return $this->getSetting('default_sort', 'new') === 'old' ? 'old' : 'new';
  }

  /**
   * Текущая сортировка из GET-параметра sort: new, old или popular.
   */
  public function currentSort(): string {
    $sort = \Drupal::request()->query->get('sort');
    if (is_string($sort) && in_array($sort, ['new', 'old', 'popular'], TRUE)) {
      return $sort;
    }

    return $this->getDefaultSort();
  }

  /**
   * Количество лайков комментария.
   */
  public function getLikeCount(int $cid): int {
    if ($cid <= 0) {
      return 0;
    }
    try {
      return (int) $this->entityTypeManager->getStorage('comment_reaction')
        ->getQuery()
        ->accessCheck(FALSE)
        ->condition('comment', $cid)
        ->condition('type', 'like')
        ->count()
        ->execute();
    }
    catch (\Throwable $e) {
      $this->logger->warning('Не удалось посчитать реакции комментария @cid: @message', [
        '@cid' => $cid,
        '@message' => $e->getMessage(),
      ]);
      return 0;
    }
  }

  /**
   * Ставил ли пользователь лайк комментарию.
   */
  public function userLiked(int $cid, int $uid): bool {
    if ($cid <= 0 || $uid <= 0) {
      return FALSE;
    }
    try {
      return (int) $this->entityTypeManager->getStorage('comment_reaction')
        ->getQuery()
        ->accessCheck(FALSE)
        ->condition('comment', $cid)
        ->condition('uid', $uid)
        ->condition('type', 'like')
        ->count()
        ->execute() > 0;
    }
    catch (\Throwable $e) {
      $this->logger->warning('Не удалось проверить реакцию пользователя @uid на комментарий @cid: @message', [
        '@uid' => $uid,
        '@cid' => $cid,
        '@message' => $e->getMessage(),
      ]);
      return FALSE;
    }
  }

  /**
   * Переключает лайк комментария.
   *
   * @return array{liked: bool, count: int}
   *   Новое состояние и счётчик.
   */
  public function toggleLike(int $cid, int $uid): array {
    $storage = $this->entityTypeManager->getStorage('comment_reaction');
    $existing = $storage->loadByProperties([
      'comment' => $cid,
      'uid' => $uid,
      'type' => 'like',
    ]);

    $liked = FALSE;
    try {
      if ($existing !== []) {
        $storage->delete($existing);
      }
      else {
        $storage->create([
          'comment' => $cid,
          'uid' => $uid,
          'type' => 'like',
        ])->save();
        $liked = TRUE;
      }
    }
    catch (\Throwable $e) {
      // Гонка двух запросов: уникальный индекс не дал создать дубль.
      $this->logger->notice('Переключение лайка комментария @cid пользователем @uid: @message', [
        '@cid' => $cid,
        '@uid' => $uid,
        '@message' => $e->getMessage(),
      ]);
      $liked = $this->userLiked($cid, $uid);
    }

    Cache::invalidateTags($this->likeCacheTags($cid));

    return [
      'liked' => $liked,
      'count' => $this->getLikeCount($cid),
    ];
  }

  /**
   * Кэш-теги виджета лайка.
   *
   * @return string[]
   */
  public function likeCacheTags(int $cid): array {
    return ['astro_community_likes:' . $cid, 'comment:' . $cid];
  }

  /**
   * Подписан ли пользователь на обсуждение материала.
   */
  public function isSubscribed(int $nid, int $uid): bool {
    if ($nid <= 0 || $uid <= 0) {
      return FALSE;
    }
    try {
      return (int) $this->entityTypeManager->getStorage('comment_subscription')
        ->getQuery()
        ->accessCheck(FALSE)
        ->condition('uid', $uid)
        ->condition('nid', $nid)
        ->count()
        ->execute() > 0;
    }
    catch (\Throwable $e) {
      $this->logger->warning('Не удалось проверить подписку @uid на материал @nid: @message', [
        '@uid' => $uid,
        '@nid' => $nid,
        '@message' => $e->getMessage(),
      ]);
      return FALSE;
    }
  }

  /**
   * Переключает подписку на обсуждение.
   */
  public function toggleSubscription(int $nid, int $uid): bool {
    $storage = $this->entityTypeManager->getStorage('comment_subscription');
    $existing = $storage->loadByProperties([
      'uid' => $uid,
      'nid' => $nid,
    ]);

    $subscribed = FALSE;
    try {
      if ($existing !== []) {
        $storage->delete($existing);
      }
      else {
        $storage->create([
          'uid' => $uid,
          'nid' => $nid,
        ])->save();
        $subscribed = TRUE;
      }
    }
    catch (\Throwable $e) {
      $this->logger->notice('Переключение подписки на материал @nid пользователем @uid: @message', [
        '@nid' => $nid,
        '@uid' => $uid,
        '@message' => $e->getMessage(),
      ]);
      $subscribed = $this->isSubscribed($nid, $uid);
    }

    Cache::invalidateTags($this->subscriptionCacheTags($nid));

    return $subscribed;
  }

  /**
   * Кэш-теги виджета подписки.
   *
   * @return string[]
   */
  public function subscriptionCacheTags(int $nid): array {
    return ['astro_community_subscription:' . $nid, 'node:' . $nid];
  }

  /**
   * ID подписчиков обсуждения.
   *
   * @return int[]
   */
  public function getSubscriberUids(int $nid): array {
    if ($nid <= 0) {
      return [];
    }
    try {
      $ids = $this->entityTypeManager->getStorage('comment_subscription')
        ->getQuery()
        ->accessCheck(FALSE)
        ->condition('nid', $nid)
        ->sort('created', 'ASC')
        ->execute();
      $uids = [];
      if ($ids !== []) {
        foreach ($this->entityTypeManager->getStorage('comment_subscription')->loadMultiple($ids) as $subscription) {
          $uid = (int) $subscription->getOwnerId();
          if ($uid > 0) {
            $uids[$uid] = $uid;
          }
        }
      }
      return array_values($uids);
    }
    catch (\Throwable $e) {
      $this->logger->warning('Не удалось загрузить подписчиков материала @nid: @message', [
        '@nid' => $nid,
        '@message' => $e->getMessage(),
      ]);
      return [];
    }
  }

  /**
   * Мягко ли удалён комментарий.
   */
  public function isDeleted(int $cid): bool {
    if ($cid <= 0) {
      return FALSE;
    }
    if (array_key_exists($cid, $this->deletedCache)) {
      return $this->deletedCache[$cid];
    }
    $deleted = FALSE;
    try {
      $schema = $this->database->schema();
      if ($schema->tableExists('astro_community_deleted_comment')) {
        $deleted = (bool) $this->database->select('astro_community_deleted_comment', 'd')
          ->fields('d', ['cid'])
          ->condition('cid', $cid)
          ->range(0, 1)
          ->execute()
          ->fetchField();
      }
    }
    catch (\Throwable $e) {
      $this->logger->warning('Не удалось проверить мягкое удаление комментария @cid: @message', [
        '@cid' => $cid,
        '@message' => $e->getMessage(),
      ]);
    }
    $this->deletedCache[$cid] = $deleted;

    return $deleted;
  }

  /**
   * Помечает комментарий мягко удалённым.
   */
  public function markDeleted(int $cid, int $uid): void {
    if ($cid <= 0) {
      return;
    }
    try {
      $this->database->merge('astro_community_deleted_comment')
        ->keys(['cid' => $cid])
        ->fields([
          'uid' => $uid,
          'deleted' => $this->time->getCurrentTime(),
        ])
        ->execute();
      $this->deletedCache[$cid] = TRUE;
      Cache::invalidateTags(array_merge($this->likeCacheTags($cid), ['comment_list']));
      $comment = $this->entityTypeManager->getStorage('comment')->load($cid);
      if ($comment instanceof CommentInterface) {
        $entity = $comment->getCommentedEntity();
        if ($entity !== NULL) {
          Cache::invalidateTags($entity->getCacheTags());
        }
      }
    }
    catch (\Throwable $e) {
      $this->logger->error('Не удалось пометить комментарий @cid удалённым: @message', [
        '@cid' => $cid,
        '@message' => $e->getMessage(),
      ]);
      throw $e;
    }
  }

  /**
   * Есть ли у комментария ответы.
   */
  public function hasReplies(int $cid): bool {
    if ($cid <= 0) {
      return FALSE;
    }
    try {
      return (bool) $this->database->select('comment_field_data', 'c')
        ->fields('c', ['cid'])
        ->condition('pid', $cid)
        ->condition('default_langcode', 1)
        ->range(0, 1)
        ->execute()
        ->fetchField();
    }
    catch (\Throwable $e) {
      return FALSE;
    }
  }

  /**
   * Есть ли активные жалобы на комментарий (new или resolved).
   */
  public function hasActiveReports(int $cid): bool {
    if ($cid <= 0 || $this->entityTypeManager->getDefinition('comment_report', FALSE) === NULL) {
      return FALSE;
    }
    try {
      $storage = $this->entityTypeManager->getStorage('comment_report');
      $query = $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('comment', $cid)
        ->condition('status', ['new', 'resolved'], 'IN');
      return (int) $query->count()->execute() > 0;
    }
    catch (\Throwable $e) {
      $this->logger->warning('Не удалось проверить жалобы на комментарий @cid: @message', [
        '@cid' => $cid,
        '@message' => $e->getMessage(),
      ]);
      return FALSE;
    }
  }

  /**
   * Есть ли у комментария рассмотренная жалоба (признак скрытия модератором).
   */
  public function hasResolvedReport(int $cid): bool {
    if ($cid <= 0 || $this->entityTypeManager->getDefinition('comment_report', FALSE) === NULL) {
      return FALSE;
    }
    try {
      return (int) $this->entityTypeManager->getStorage('comment_report')
        ->getQuery()
        ->accessCheck(FALSE)
        ->condition('comment', $cid)
        ->condition('status', 'resolved')
        ->count()
        ->execute() > 0;
    }
    catch (\Throwable $e) {
      return FALSE;
    }
  }

  /**
   * Нужно ли при удалении оставить заглушку вместо физического удаления.
   */
  public function shouldSoftDelete(int $cid): bool {
    return $this->hasReplies($cid) || $this->hasActiveReports($cid);
  }

  /**
   * Рассылались ли уведомления по комментарию.
   */
  public function isNotified(int $cid): bool {
    if ($cid <= 0) {
      return FALSE;
    }
    try {
      if (!$this->database->schema()->tableExists('astro_community_notified_comment')) {
        return FALSE;
      }
      return (bool) $this->database->select('astro_community_notified_comment', 'n')
        ->fields('n', ['cid'])
        ->condition('cid', $cid)
        ->range(0, 1)
        ->execute()
        ->fetchField();
    }
    catch (\Throwable $e) {
      return FALSE;
    }
  }

  /**
   * Помечает, что уведомления по комментарию уже разосланы.
   */
  public function markNotified(int $cid): void {
    if ($cid <= 0) {
      return;
    }
    try {
      $this->database->merge('astro_community_notified_comment')
        ->keys(['cid' => $cid])
        ->fields(['created' => $this->time->getCurrentTime()])
        ->execute();
    }
    catch (\Throwable $e) {
      $this->logger->warning('Не удалось отметить рассылку уведомлений по комментарию @cid: @message', [
        '@cid' => $cid,
        '@message' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Корневой комментарий ветки.
   */
  public function getRootComment(CommentInterface $comment): ?CommentInterface {
    $root = $comment;
    $guard = 0;
    while ($guard++ < 20) {
      $parent = $root->getParentComment();
      if (!$parent instanceof CommentInterface) {
        break;
      }
      $root = $parent;
    }

    return $root;
  }

  /**
   * Номер страницы комментария при выбранной сортировке.
   *
   * Нужен для редиректа после сохранения: ядро считает страницу по порядку
   * thread, а при сортировке «Сначала новые» порядок верхнего уровня другой.
   */
  public function getDisplayPage(CommentInterface $comment, string $sort, bool $includeUnpublished = FALSE): int {
    $entity = $comment->getCommentedEntity();
    if (!$entity instanceof NodeInterface || $comment->id() === NULL) {
      return 0;
    }
    $field_name = $comment->getFieldName();
    $per_page = (int) $entity->getFieldDefinition($field_name)->getSetting('per_page');
    if ($per_page <= 0) {
      return 0;
    }

    try {
      $query = $this->database->select('comment_field_data', 'c')
        ->condition('c.entity_type', 'node')
        ->condition('c.entity_id', (int) $entity->id())
        ->condition('c.field_name', $field_name)
        ->condition('c.default_langcode', 1);
      if (!$includeUnpublished) {
        $query->condition('c.status', 1);
      }

      $thread = (string) $comment->getThread();
      $thread_order = substr($thread, 0, -1);
      $root_expr = "SUBSTRING_INDEX(SUBSTRING(c.thread, 1, LENGTH(c.thread) - 1), '.', 1)";
      if ($sort === 'old') {
        $query->where('SUBSTRING(c.thread, 1, LENGTH(c.thread) - 1) < :thread', [':thread' => $thread_order]);
      }
      elseif ($sort === 'popular') {
        $root = $this->getRootComment($comment);
        $root_segment = $root !== NULL ? explode('.', substr((string) $root->getThread(), 0, -1))[0] : explode('.', $thread_order)[0];
        $root_likes = $root !== NULL ? $this->getLikeCount((int) $root->id()) : 0;
        $likes_expr = "(SELECT COUNT(*) FROM astro_community_reaction r JOIN comment_field_data cr ON cr.cid = r.comment WHERE r.type = 'like' AND SUBSTRING(cr.thread, 1, LENGTH(cr.thread) - 1) = $root_expr)";
        $query->where("(($likes_expr) > :likes OR (($likes_expr) = :likes AND $root_expr > :root) OR (($likes_expr) = :likes AND $root_expr = :root AND SUBSTRING(c.thread, 1, LENGTH(c.thread) - 1) < :thread))", [
          ':likes' => $root_likes,
          ':root' => $root_segment,
          ':thread' => $thread_order,
        ]);
      }
      else {
        $root = explode('.', $thread_order)[0];
        $query->where("($root_expr > :root OR ($root_expr = :root AND SUBSTRING(c.thread, 1, LENGTH(c.thread) - 1) < :thread))", [
          ':root' => $root,
          ':thread' => $thread_order,
        ]);
      }
      $before = (int) $query->countQuery()->execute()->fetchField();
      return (int) intdiv($before, $per_page);
    }
    catch (\Throwable $e) {
      $this->logger->warning('Не удалось вычислить страницу комментария @cid: @message', [
        '@cid' => $comment->id(),
        '@message' => $e->getMessage(),
      ]);
      return 0;
    }
  }

  /**
   * Глубина комментария в дереве: 1 - верхний уровень, 2 - ответ.
   */
  public function getCommentDepth(CommentInterface $comment): int {
    $depth = 1;
    $parent = $comment->getParentComment();
    $guard = 0;
    while ($parent instanceof CommentInterface && $guard++ < 20) {
      $depth++;
      $parent = $parent->getParentComment();
    }

    return $depth;
  }

  /**
   * Можно ли ответить на комментарий (по правам, глубине и статусу).
   */
  public function canReply(CommentInterface $comment, AccountInterface $account): bool {
    if ($comment->isNew() || !$comment->isPublished() || $this->isDeleted((int) $comment->id())) {
      return FALSE;
    }
    if ($this->getCommentDepth($comment) >= 2) {
      return FALSE;
    }
    if (!$account->hasPermission('post comments')) {
      return FALSE;
    }
    $entity = $comment->getCommentedEntity();
    if (!$entity instanceof NodeInterface || !$entity->isPublished()) {
      return FALSE;
    }
    $field_name = $comment->getFieldName();
    if (!$entity->hasField($field_name)) {
      return FALSE;
    }

    return (int) $entity->get($field_name)->status === 2;
  }

  /**
   * Настройки уведомлений пользователя.
   *
   * @return array{replies: bool, mentions: bool, subscriptions: bool}
   */
  public function getNotificationSettings(int $uid): array {
    if ($uid <= 0) {
      return [
        'replies' => FALSE,
        'mentions' => FALSE,
        'subscriptions' => FALSE,
      ];
    }
    $stored = $this->userData->get(self::USER_DATA_MODULE, $uid, self::USER_DATA_KEY);
    if (!is_array($stored)) {
      return self::NOTIFICATION_DEFAULTS;
    }
    $settings = [];
    foreach (self::NOTIFICATION_DEFAULTS as $key => $default) {
      $settings[$key] = array_key_exists($key, $stored) ? (bool) $stored[$key] : $default;
    }

    return $settings;
  }

  /**
   * Сохраняет настройки уведомлений пользователя.
   *
   * @param array{replies?: mixed, mentions?: mixed, subscriptions?: mixed} $settings
   *   Значения чекбоксов.
   */
  public function saveNotificationSettings(int $uid, array $settings): void {
    if ($uid <= 0) {
      return;
    }
    $values = [];
    foreach (array_keys(self::NOTIFICATION_DEFAULTS) as $key) {
      $values[$key] = !empty($settings[$key]) ? 1 : 0;
    }
    $this->userData->set(self::USER_DATA_MODULE, $uid, self::USER_DATA_KEY, $values);
  }

  /**
   * Включён ли у пользователя конкретный тип уведомлений.
   */
  public function isNotificationEnabled(int $uid, string $type): bool {
    $settings = $this->getNotificationSettings($uid);

    return !empty($settings[$type]);
  }

  /**
   * Количество комментариев материала для текущего режима просмотра.
   */
  public function getCommentCount(NodeInterface $node, string $fieldName, bool $includeUnpublished = FALSE): int {
    try {
      $query = $this->database->select('comment_field_data', 'c')
        ->condition('c.entity_type', 'node')
        ->condition('c.entity_id', (int) $node->id())
        ->condition('c.field_name', $fieldName)
        ->condition('c.default_langcode', 1);
      if (!$includeUnpublished) {
        $query->condition('c.status', 1);
      }
      return (int) $query->countQuery()->execute()->fetchField();
    }
    catch (\Throwable $e) {
      return 0;
    }
  }

  /**
   * Данные для ссылки «Показать ещё» и счётчиков страницы.
   *
   * @return array{page: int, per_page: int, total: int, shown: int, remaining: int, has_more: bool, next_page: int}
   */
  public function getMoreInfo(NodeInterface $node, string $fieldName, int $perPage, bool $includeUnpublished = FALSE): array {
    $request = \Drupal::request();
    $pageParam = $request->query->get('page');
    if (is_array($pageParam)) {
      $pageParam = reset($pageParam);
    }
    $page = max(0, (int) $pageParam);
    $perPage = max(0, $perPage);
    $total = $this->getCommentCount($node, $fieldName, $includeUnpublished);
    if ($perPage <= 0) {
      return [
        'page' => 0,
        'per_page' => 0,
        'total' => $total,
        'shown' => $total,
        'remaining' => 0,
        'has_more' => FALSE,
        'next_page' => 0,
      ];
    }
    $offset = $page * $perPage;
    $shown = max(0, min($perPage, $total - $offset));
    $remaining = max(0, $total - ($offset + $shown));
    $hasMore = $total > ($offset + $perPage);

    return [
      'page' => $page,
      'per_page' => $perPage,
      'total' => $total,
      'shown' => $shown,
      'remaining' => $remaining,
      'has_more' => $hasMore,
      'next_page' => $hasMore ? $page + 1 : 0,
    ];
  }

  /**
   * Текущий URI запроса для возврата после POST-действия.
   */
  public function currentRedirect(): string {
    $uri = \Drupal::request()->getRequestUri();
    if ($uri === '' || !str_starts_with($uri, '/') || str_starts_with($uri, '//') || str_contains($uri, '\\')) {
      return '/';
    }

    return $uri;
  }

  /**
   * Собирает дерево комментариев (2 уровня) из render-массивов ядра.
   *
   * @param array $builds
   *   Render-массив комментариев (ключи - cid) из поля комментариев.
   *
   * @return array<int, array{comment: array, children: array}>
   *   Лес комментариев: корни с вложенными ответами.
   */
  public function tree(array $builds): array {
    $items = [];
    foreach ($builds as $key => $build) {
      if (!is_int($key) && !ctype_digit((string) $key)) {
        continue;
      }
      if (!is_array($build) || !isset($build['#entity']) || !$build['#entity'] instanceof CommentInterface) {
        continue;
      }
      $cid = (int) $key;
      // Ядро оборачивает комментарии в <div class="indented">; для своего
      // дерева эти обёртки не нужны.
      unset($build['#prefix'], $build['#suffix']);
      $items[$cid] = [
        'build' => $build,
        'pid' => (int) ($build['#entity']->get('pid')->value ?? 0),
      ];
    }

    $roots = [];
    $children = [];
    foreach ($items as $cid => $item) {
      $root = $cid;
      $cursor = $item['pid'];
      $guard = 0;
      while ($cursor > 0 && isset($items[$cursor]) && $guard++ < 20) {
        $root = $cursor;
        $cursor = $items[$cursor]['pid'];
      }
      if ($root === $cid) {
        $roots[] = $cid;
      }
      else {
        $children[$root][] = $cid;
      }
    }

    $tree = [];
    foreach ($roots as $root) {
      $childBuilds = [];
      foreach ($children[$root] ?? [] as $childCid) {
        $childBuilds[] = $items[$childCid]['build'];
      }
      $tree[] = [
        'comment' => $items[$root]['build'],
        'children' => $childBuilds,
      ];
    }

    return $tree;
  }

  /**
   * Контекст виджета лайка для текущего пользователя.
   *
   * @return array<string, mixed>
   *   Пустой массив, если лайк недоступен. Для гостя при count > 0 -
   *   read-only контекст (readonly, count, label, aria_label).
   */
  public function likeContext(CommentInterface $comment, AccountInterface $account): array {
    $cid = (int) $comment->id();
    if ($cid <= 0 || !$comment->isPublished() || $this->isDeleted($cid)) {
      return [];
    }
    $count = $this->getLikeCount($cid);

    // Гость видит только счётчик (без кнопки) и только если отметки есть.
    // Пустой счётчик гостю не показываем, чтобы не шуметь нулями.
    if (!$account->isAuthenticated()) {
      if ($count <= 0) {
        return [];
      }

      return [
        'cid' => $cid,
        'count' => $count,
        'readonly' => TRUE,
        'label' => 'Нравится',
        'aria_label' => strtr('Нравится, отметок: {count}', ['{count}' => (string) $count]),
      ];
    }

    $liked = $this->userLiked($cid, (int) $account->id());

    return [
      'cid' => $cid,
      'count' => $count,
      'liked' => $liked,
      'action' => Url::fromRoute('astro_community.like', ['comment' => $cid])->toString(),
      'token' => \Drupal::csrfToken()->get('astro_community:like:' . $cid),
      'redirect' => $this->currentRedirect(),
      'label' => 'Нравится',
      'aria_label' => $liked
        ? strtr('Нравится, вы отметили, отметок: {count}', ['{count}' => (string) $count])
        : strtr('Нравится, отметок: {count}', ['{count}' => (string) $count]),
      'aria_pressed' => 'Нравится, вы отметили, отметок: {count}',
      'aria_unpressed' => 'Нравится, отметок: {count}',
      'message_added' => 'Спасибо, отметили.',
      'message_removed' => 'Отметка снята.',
      'message_error' => 'Не удалось сохранить отметку. Попробуйте ещё раз.',
    ];
  }

  /**
   * Контекст виджета подписки на обсуждение.
   *
   * @return array<string, mixed>
   *   Пустой массив, если подписка недоступна.
   */
  public function subscribeContext(NodeInterface $node, string $fieldName, AccountInterface $account): array {
    if (!$node->isPublished() || !$account->isAuthenticated() || !$node->hasField($fieldName)) {
      return [];
    }
    if ((int) $node->get($fieldName)->status !== 2) {
      return [];
    }
    $nid = (int) $node->id();
    $uid = (int) $account->id();
    $subscribed = $this->isSubscribed($nid, $uid);

    return [
      'nid' => $nid,
      'subscribed' => $subscribed,
      'action' => Url::fromRoute('astro_community.subscribe', ['node' => $nid])->toString(),
      'token' => \Drupal::csrfToken()->get('astro_community:subscribe:' . $nid),
      'redirect' => $this->currentRedirect(),
      'label_subscribe' => 'Подписаться на обсуждение',
      'label_unsubscribe' => 'Отписаться от обсуждения',
      'note_subscribed' => 'Вы получите уведомление, когда в этом обсуждении появится новый комментарий.',
      'note_unsubscribed' => 'Уведомления о новых комментариях в этом обсуждении приходить не будут.',
      'message_subscribed' => 'Вы подписались на обсуждение.',
      'message_unsubscribed' => 'Вы отписались от обсуждения.',
      'message_error' => 'Не удалось изменить подписку. Попробуйте ещё раз.',
      'aria' => 'Подписка на обсуждение',
    ];
  }

  /**
   * Флаги, действия и подписи для шаблона комментария.
   *
   * @return array<string, mixed>
   */
  public function commentFlags(CommentInterface $comment, AccountInterface $account): array {
    $cid = (int) $comment->id();
    $deleted = $this->isDeleted($cid);
    $depth = $this->getCommentDepth($comment);
    $level = $depth > 1 ? 2 : 1;
    $pending = !$comment->isPublished();
    $hidden = $pending && $this->hasResolvedReport($cid);
    $status = $deleted ? 'deleted' : ($pending ? ($hidden ? 'hidden' : 'pending') : 'published');

    $owner = $comment->getOwner();
    $authorName = $comment->getAuthorName();
    if ($authorName === '' && $owner instanceof UserInterface) {
      $authorName = (string) $owner->getDisplayName();
    }
    if ($authorName === '') {
      $authorName = 'Гость';
    }
    $authorUrl = NULL;
    if ($owner instanceof UserInterface && !$owner->isAnonymous()) {
      $authorUrl = Url::fromRoute('entity.user.canonical', ['user' => $owner->id()])->toString();
    }

    $hasReplies = $deleted ? $this->hasReplies($cid) : FALSE;
    $stubText = $hasReplies
      ? 'Автор удалил комментарий. Ответы на него остались.'
      : 'Автор удалил комментарий.';

    $request = \Drupal::request();
    $replyOpen = $request->isMethod('POST')
      && (int) $request->request->get('astro_community_reply_pid') === $cid;
    return [
      'cid' => $cid,
      'depth' => $depth,
      'level' => $level,
      'status' => $status,
      'deleted' => $deleted,
      'pending' => $pending,
      'hidden' => $hidden,
      'has_replies' => $hasReplies,
      'stub_text' => $stubText,
      'author_name' => $authorName,
      'author_url' => $authorUrl,
      'author_initial' => mb_strtoupper(mb_substr($authorName, 0, 1)),
      'created' => $this->dateFormatter->format($comment->getCreatedTime(), 'astro_date_datetime'),
      'created_iso' => $this->dateFormatter->format($comment->getCreatedTime(), 'html_datetime'),
      'changed' => $this->dateFormatter->format($comment->getChangedTime(), 'astro_date_datetime'),
      'changed_iso' => $this->dateFormatter->format($comment->getChangedTime(), 'html_datetime'),
      'edited' => $comment->getChangedTime() > $comment->getCreatedTime(),
      'reply_open' => $replyOpen,
      'can_reply' => $this->canReply($comment, $account),
      'actions' => $this->commentActions($comment, $account),
    ];
  }

  /**
   * Действия над комментарием с учётом прав, времени и модуля модерации.
   *
   * @return array<string, array<string, mixed>>
   */
  public function commentActions(CommentInterface $comment, AccountInterface $account): array {
    $cid = (int) $comment->id();
    $actions = [];
    if ($cid <= 0 || $this->isDeleted($cid)) {
      return $actions;
    }

    if ($this->canReply($comment, $account)) {
      $entity = $comment->getCommentedEntity();
      if ($entity instanceof NodeInterface) {
        $actions['reply'] = [
          'label' => 'Ответить',
          'url' => Url::fromRoute('comment.reply', [
            'entity_type' => 'node',
            'entity' => $entity->id(),
            'field_name' => $comment->getFieldName(),
            'pid' => $cid,
          ])->toString(),
          'attributes' => [
            'data-astro-reply-toggle' => 'reply-' . $cid,
            'aria-controls' => 'reply-' . $cid,
            'aria-expanded' => 'false',
          ],
        ];
      }
    }

    if ($comment->access('update', $account)) {
      $actions['edit'] = [
        'label' => 'Редактировать',
        'url' => $comment->toUrl('edit-form')->toString(),
      ];
    }

    if ($comment->access('delete', $account)) {
      $actions['delete'] = [
        'label' => 'Удалить',
        'url' => $comment->toUrl('delete-form')->toString(),
        'danger' => TRUE,
      ];
    }

    $reportUrl = $this->reportUrl($comment, $account);
    if ($reportUrl !== NULL) {
      $actions['report'] = [
        'label' => 'Пожаловаться',
        'url' => $reportUrl,
        'attributes' => ['data-astro-report' => 'true'],
      ];
    }

    return $actions;
  }

  /**
   * URL формы жалобы, если модуль модерации доступен.
   */
  public function reportUrl(CommentInterface $comment, AccountInterface $account): ?string {
    $cid = (int) $comment->id();
    if ($cid <= 0 || !$comment->isPublished() || $this->isDeleted($cid) || !$account->hasPermission('report comments')) {
      return NULL;
    }
    if ((int) $comment->getOwnerId() === (int) $account->id()) {
      return NULL;
    }
    if (!\Drupal::moduleHandler()->moduleExists('astro_moderation')) {
      return NULL;
    }
    try {
      return Url::fromRoute('astro_moderation.report_comment', ['comment' => $cid])->toString();
    }
    catch (\Throwable $e) {
      // Маршрут мог не зарегистрироваться: строим путь с учётом base path.
      return base_path() . 'comment/' . $cid . '/report';
    }
  }

  /**
   * Обычный текст комментария без HTML.
   */
  public function plainText(string $raw): string {
    $text = Html::decodeEntities(strip_tags($raw));
    $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

    return trim($text);
  }

  /**
   * Нормализует текст для сравнения повторов.
   */
  public function normalizeForCompare(string $raw): string {
    return mb_strtolower($this->plainText($raw));
  }

  /**
   * Считает ссылки: <a href>, http(s):// и www. в тексте.
   */
  public function countLinks(string $raw): int {
    $count = 0;
    try {
      $dom = Html::load($raw);
      $xpath = new \DOMXPath($dom);
      $anchors = $xpath->query('//a[@href]');
      if ($anchors !== FALSE) {
        $count += $anchors->length;
      }
      $nodes = $xpath->query('//text()[not(ancestor::a) and not(ancestor::code) and not(ancestor::pre)]');
      if ($nodes !== FALSE) {
        foreach ($nodes as $node) {
          if ($node instanceof \DOMText) {
            $matched = preg_match_all('~(?:https?://|www\.)[^\s<]+~iu', (string) $node->nodeValue, $matches);
            if ($matched) {
              $count += $matched;
            }
          }
        }
      }
    }
    catch (\Throwable $e) {
      $count = preg_match_all('~(?:https?://|www\.|href\s*=)[^\s<]+~iu', $raw) ?: 0;
    }

    return $count;
  }

  /**
   * Есть ли в тексте стоп-слово.
   */
  public function containsStopWord(string $plain): bool {
    foreach ($this->getStopWords() as $word) {
      if (str_contains($word, ' ')) {
        if (mb_strpos($plain, $word) !== FALSE) {
          return TRUE;
        }
        continue;
      }
      $pattern = '/(?<![\p{L}\p{N}])' . preg_quote($word, '/') . '(?![\p{L}\p{N}])/u';
      if (preg_match($pattern, $plain)) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Похожий комментарий уже отправлялся этим автором недавно.
   */
  public function isDuplicate(string $raw, int $uid, ?CommentInterface $existing = NULL): bool {
    $window = $this->getDuplicateWindow();
    if ($window <= 0 || $uid <= 0) {
      return FALSE;
    }
    $normalized = $this->normalizeForCompare($raw);
    if ($normalized === '') {
      return FALSE;
    }
    $since = $this->time->getCurrentTime() - $window;
    try {
      $storage = $this->entityTypeManager->getStorage('comment');
      $query = $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('uid', $uid)
        ->condition('created', $since, '>=');
      if ($existing !== NULL && $existing->id() !== NULL) {
        $query->condition('cid', (int) $existing->id(), '<>');
      }
      $ids = $query->execute();
      if ($ids === []) {
        return FALSE;
      }
      foreach ($storage->loadMultiple($ids) as $comment) {
        if (!$comment instanceof CommentInterface) {
          continue;
        }
        $body = (string) ($comment->get('comment_body')->value ?? '');
        if ($this->normalizeForCompare($body) === $normalized) {
          return TRUE;
        }
      }
    }
    catch (\Throwable $e) {
      $this->logger->warning('Не удалось проверить повтор комментария: @message', ['@message' => $e->getMessage()]);
    }

    return FALSE;
  }

  /**
   * Проверяет текст комментария на антиспам-ограничения.
   *
   * @return array<string, \Drupal\Core\StringTranslation\TranslatableMarkup>
   *   Ошибки по ключам правил: empty, too_short, too_long, too_many_links,
   *   stop_words, duplicate, flood.
   */
  public function validateCommentText(string $raw, int $uid, ?CommentInterface $existing = NULL, bool $checkDuplicate = TRUE, bool $checkFlood = TRUE): array {
    $errors = [];
    $plain = $this->plainText($raw);
    $length = mb_strlen($plain);

    if ($length === 0) {
      $errors['empty'] = $this->t('Комментарий не может быть пустым. Напишите хотя бы несколько слов.');
      return $errors;
    }

    $min = $this->getMinLength();
    if ($length < $min) {
      $errors['too_short'] = $this->t('Комментарий слишком короткий. Напишите хотя бы @min знаков: так проще понять мысль.', ['@min' => $min]);
    }
    if ($length > self::MAX_LENGTH) {
      $errors['too_long'] = $this->t('Комментарий слишком длинный. Сократите текст и попробуйте снова.');
    }

    $maxLinks = $this->getMaxLinks();
    if ($this->countLinks($raw) > $maxLinks) {
      $errors['too_many_links'] = $maxLinks === 0
        ? $this->t('В комментарии нельзя оставлять ссылки. Уберите ссылку и попробуйте снова.')
        : $this->t('В комментарии можно оставить не больше @max ссылок. Уберите лишние и попробуйте снова.', ['@max' => $maxLinks]);
    }

    if ($this->containsStopWord($plain)) {
      $errors['stop_words'] = $this->t('Комментарий не отправлен: в нём есть слова, которые запрещены правилами общения. Переформулируйте мысль и попробуйте снова.');
    }

    if ($checkDuplicate && $this->isDuplicate($raw, $uid, $existing)) {
      $errors['duplicate'] = $this->t('Похоже, такой комментарий вы уже отправляли. Проверьте обсуждение: возможно, он уже опубликован.');
    }

    if ($checkFlood && !$this->flood->isAllowed(self::FLOOD_NAME, $this->getFloodLimit(), $this->getFloodWindow(), $uid)) {
      $minutes = max(1, (int) ceil($this->getFloodWindow() / 60));
      $errors['flood'] = $this->t('Слишком много комментариев подряд. Подождите @minutes мин. и попробуйте снова.', ['@minutes' => $minutes]);
    }

    return $errors;
  }

  /**
   * Учитывает отправку комментария в антифлуде.
   */
  public function registerFlood(int $uid, ?string $ip = NULL): void {
    $identifier = $uid > 0 ? $uid : ($ip ?? \Drupal::request()->getClientIp());
    if ($identifier === NULL || $identifier === '') {
      return;
    }
    try {
      $this->flood->register(self::FLOOD_NAME, $this->getFloodWindow(), $identifier);
    }
    catch (\Throwable $e) {
      $this->logger->warning('Не удалось зарегистрировать событие антифлуда: @message', ['@message' => $e->getMessage()]);
    }
  }

  /**
   * Применяет политику премодерации к новому комментарию из формы.
   */
  public function applyPremoderation(CommentInterface $comment, AccountInterface $account): void {
    if (!$comment->isNew()) {
      return;
    }
    // Правило действует только для интерактивной отправки от имени автора:
    // программно созданные комментарии (наполнение, импорт) не переписываем.
    if (!$account->isAuthenticated() || (int) $comment->getOwnerId() !== (int) $account->id()) {
      return;
    }
    $skip = $account->hasPermission('skip comment approval');
    if ($this->isPremoderationEnabled()) {
      if (!$skip) {
        $comment->setUnpublished();
      }
    }
    elseif (!$skip) {
      $comment->setPublished();
    }
  }

  /**
   * Короткий фрагмент текста комментария для уведомлений.
   */
  public function getExcerpt(string $raw, int $length = 120): string {
    $plain = $this->plainText($raw);
    if ($plain === '') {
      return '';
    }

    return (string) Unicode::truncate($plain, $length, TRUE, TRUE);
  }

  /**
   * Переводит строку интерфейса.
   */
  private function t(string $string, array $args = []): TranslatableMarkup {
    return new TranslatableMarkup($string, $args, [], $this->translation);
  }

}
