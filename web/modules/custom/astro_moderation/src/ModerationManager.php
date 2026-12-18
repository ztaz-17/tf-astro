<?php

declare(strict_types=1);

namespace Drupal\astro_moderation;

use Drupal\astro_moderation\Entity\CommentReportInterface;
use Drupal\astro_moderation\Entity\ContestReportInterface;
use Drupal\astro_moderation\Entity\ForumReportInterface;
use Drupal\astro_moderation\Entity\ModerationLogInterface;
use Drupal\astro_notify\NotificationManagerInterface;
use Drupal\comment\CommentInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;
use Psr\Log\LoggerInterface;

/**
 * Сервис модерации комментариев.
 *
 * Создаёт жалобы, применяет решения модератора (скрыть/восстановить/отклонить),
 * пишет журнал moderation_log и уведомляет автора комментария через
 * astro_notify, если модуль уведомлений включён.
 */
final class ModerationManager implements ModerationManagerInterface {

  /**
   * Причины жалобы: машинный код => подпись в интерфейсе.
   *
   * Ключи и подписи синхронизированы с stage5_data.json (moderation.reasons).
   */
  public const REASON_LABELS = [
    'spam' => 'Спам, реклама или подозрительные ссылки',
    'abuse' => 'Оскорбления, травля или угрозы',
    'hate' => 'Вражда по признаку',
    'personal_data' => 'Чужие персональные данные',
    'illegal' => 'Запрещённый контент',
    'off_topic' => 'Не по теме обсуждения',
    'other' => 'Другое',
  ];

  /**
   * Описания причин: машинный код => пояснение.
   */
  public const REASON_DESCRIPTIONS = [
    'spam' => 'Навязчивая реклама, массовые рассылки, ссылки на сомнительные сайты и схемы заработка.',
    'abuse' => 'Грубые слова в адрес человека или группы людей, унижение, угрозы, в том числе в шутку.',
    'hate' => 'Высказывания, разжигающие вражду по национальности, религии, полу, возрасту, внешности или убеждениям.',
    'personal_data' => 'Адреса, телефоны, документы, переписка или другие личные сведения без согласия человека.',
    'illegal' => 'Материалы, запрещённые законом, в том числе вредные для детей.',
    'off_topic' => 'Комментарий не относится к материалу или мешает разговору.',
    'other' => 'Опишите проблему в поле «Комментарий к жалобе».',
  ];

  /**
   * Причины, для которых обязательно пояснение пользователя.
   */
  public const NOTE_REQUIRED_REASONS = ['other'];

  /**
   * Причина восстановления по умолчанию, если модератор её не указал.
   */
  private const DEFAULT_RESTORE_REASON = 'Восстановление комментария';

  /**
   * Причина восстановления темы по умолчанию.
   */
  private const DEFAULT_RESTORE_TOPIC_REASON = 'Восстановление темы';

  /**
   * Причина блокировки по умолчанию.
   */
  private const DEFAULT_BLOCK_REASON = 'Блокировка модератором';

  /**
   * Причина восстановления работы по умолчанию.
   */
  private const DEFAULT_RESTORE_CONTEST_REASON = 'Восстановление работы';

  /**
   * Конструктор сервиса.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly AccountProxyInterface $currentUser,
    private readonly LoggerInterface $logger,
    private readonly ?NotificationManagerInterface $notificationManager = NULL,
    private readonly ?object $communityManager = NULL,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getReasonOptions(): array {
    return self::REASON_LABELS;
  }

  /**
   * {@inheritdoc}
   */
  public function getReasonLabel(string $reason): string {
    return self::REASON_LABELS[$reason] ?? $reason;
  }

  /**
   * {@inheritdoc}
   */
  public function getReasonDescriptions(): array {
    return self::REASON_DESCRIPTIONS;
  }

  /**
   * {@inheritdoc}
   */
  public function isNoteRequired(string $reason): bool {
    return in_array($reason, self::NOTE_REQUIRED_REASONS, TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function getReportStatusLabel(string $status): string {
    return CommentReportInterface::STATUS_LABELS[$status] ?? $status;
  }

  /**
   * {@inheritdoc}
   */
  public function getActionLabel(string $action): string {
    return ModerationLogInterface::ACTION_LABELS[$action] ?? $action;
  }

  /**
   * {@inheritdoc}
   */
  public function createReport(CommentInterface $comment, int $uid, string $reason, string $details = ''): CommentReportInterface {
    $reason = trim($reason);
    if (!isset(self::REASON_LABELS[$reason])) {
      throw new \InvalidArgumentException('Выберите причину жалобы из списка.');
    }
    $details = trim($details);
    if (mb_strlen($details) > self::MAX_TEXT_LENGTH) {
      throw new \InvalidArgumentException(sprintf('Текст жалобы не должен превышать %d символов.', self::MAX_TEXT_LENGTH));
    }
    if ($this->isNoteRequired($reason) && $details === '') {
      throw new \InvalidArgumentException('Опишите ситуацию: для причины «Другое» нужен комментарий.');
    }
    if ($uid <= 0) {
      throw new \RuntimeException('Жалобы могут отправлять только зарегистрированные читатели.');
    }
    if ((int) $comment->getOwnerId() === $uid) {
      throw new \RuntimeException('На свой комментарий жаловаться нельзя.');
    }
    if (!$comment->isPublished()) {
      throw new \RuntimeException('Комментарий уже скрыт модератором, жалоба не нужна.');
    }
    if ($this->isCommentDeleted((int) $comment->id())) {
      throw new \RuntimeException('Комментарий уже удалён, жалоба не нужна.');
    }
    $commentId = (int) $comment->id();
    if ($this->hasPendingReport($commentId, $uid)) {
      throw new \RuntimeException('Вы уже жаловались на этот комментарий. Модератор проверит его.');
    }

    $storage = $this->entityTypeManager->getStorage('comment_report');
    /** @var \Drupal\astro_moderation\Entity\CommentReportInterface $report */
    $report = $storage->create([
      'comment' => $commentId,
      'uid' => $uid,
      'reason' => $reason,
      'details' => $details,
      'status' => CommentReportInterface::STATUS_NEW,
    ]);
    $report->save();

    return $report;
  }

  /**
   * {@inheritdoc}
   */
  public function hasPendingReport(int $commentId, int $uid): bool {
    if ($commentId <= 0 || $uid <= 0) {
      return FALSE;
    }

    $count = $this->entityTypeManager->getStorage('comment_report')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('comment', $commentId)
      ->condition('uid', $uid)
      ->condition('status', CommentReportInterface::STATUS_NEW)
      ->count()
      ->execute();

    return (int) $count > 0;
  }

  /**
   * {@inheritdoc}
   */
  public function isCommentDeleted(int $commentId): bool {
    if ($commentId <= 0 || $this->communityManager === NULL || !method_exists($this->communityManager, 'isDeleted')) {
      return FALSE;
    }

    try {
      return (bool) $this->communityManager->isDeleted($commentId);
    }
    catch (\Throwable $e) {
      $this->logger->warning('Не удалось проверить мягкое удаление комментария @cid: @message', [
        '@cid' => $commentId,
        '@message' => $e->getMessage(),
      ]);
      return FALSE;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function hideComment(CommentReportInterface $report, string $reason): void {
    $reason = trim($reason);
    if ($reason === '') {
      throw new \InvalidArgumentException('Укажите причину скрытия комментария.');
    }
    if (mb_strlen($reason) > self::MAX_TEXT_LENGTH) {
      throw new \InvalidArgumentException(sprintf('Причина скрытия не должна превышать %d символов.', self::MAX_TEXT_LENGTH));
    }

    $comment = $report->getComment();
    if (!$comment instanceof CommentInterface) {
      throw new \RuntimeException('Комментарий не найден: возможно, он уже удалён.');
    }

    $moderatorId = (int) $this->currentUser->id();
    $comment->setUnpublished();
    $comment->save();

    // Скрытие закрывает и остальные новые жалобы на этот же комментарий:
    // решение уже принято, дубли в очереди не нужны.
    $this->resolveReport($report, $reason, $moderatorId);
    $this->resolveOtherNewReports((int) $comment->id(), (int) $report->id(), $reason, $moderatorId);

    $this->writeLog(
      ModerationLogInterface::ACTION_COMMENT_HIDDEN,
      'comment',
      (int) $comment->id(),
      $reason,
    );

    $data = $this->getCommentData($comment, 0);
    $material = $data['node_title'] !== '' ? $data['node_title'] : 'обсуждению';
    $this->notifyCommentAuthor(
      $comment,
      'Комментарий скрыт модератором',
      sprintf('Ваш комментарий к материалу «%s» скрыт. Причина: %s.', $material, $reason),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function restoreComment(CommentReportInterface $report, string $reason = ''): void {
    $reason = trim($reason);
    if (mb_strlen($reason) > self::MAX_TEXT_LENGTH) {
      throw new \InvalidArgumentException(sprintf('Причина восстановления не должна превышать %d символов.', self::MAX_TEXT_LENGTH));
    }
    $logReason = $reason !== '' ? $reason : self::DEFAULT_RESTORE_REASON;

    $comment = $report->getComment();
    if (!$comment instanceof CommentInterface) {
      throw new \RuntimeException('Комментарий не найден: возможно, он уже удалён.');
    }

    $moderatorId = (int) $this->currentUser->id();
    $comment->setPublished();
    $comment->save();

    // Решённая или новая жалоба становится resolved; уже отклонённая
    // остаётся rejected (её решение не переписываем, восстановление
    // фиксируется только в журнале и уведомлении).
    if ($report->getStatus() !== CommentReportInterface::STATUS_REJECTED) {
      $this->resolveReport($report, $logReason, $moderatorId);
    }
    $this->writeLog(
      ModerationLogInterface::ACTION_COMMENT_RESTORED,
      'comment',
      (int) $comment->id(),
      $logReason,
    );

    $data = $this->getCommentData($comment, 0);
    $material = $data['node_title'] !== '' ? $data['node_title'] : 'обсуждению';
    $this->notifyCommentAuthor(
      $comment,
      'Комментарий восстановлен',
      sprintf('Ваш комментарий к материалу «%s» снова виден в обсуждении.', $material),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function rejectReport(CommentReportInterface $report, string $note = ''): void {
    $note = trim($note);
    if (mb_strlen($note) > self::MAX_TEXT_LENGTH) {
      throw new \InvalidArgumentException(sprintf('Комментарий к решению не должен превышать %d символов.', self::MAX_TEXT_LENGTH));
    }
    if ($report->getStatus() !== CommentReportInterface::STATUS_NEW) {
      throw new \RuntimeException('Жалоба уже рассмотрена.');
    }

    $report->set('status', CommentReportInterface::STATUS_REJECTED);
    $report->set('moderator', (int) $this->currentUser->id());
    $report->set('resolution_note', $note);
    $report->save();

    $this->writeLog(
      ModerationLogInterface::ACTION_REPORT_REJECTED,
      'comment_report',
      (int) $report->id(),
      $note,
    );
  }

  /**
   * {@inheritdoc}
   */
  public function createForumReport(NodeInterface $topic, int $uid, string $reason, string $note = ''): ForumReportInterface {
    $reason = trim($reason);
    if (!isset(self::REASON_LABELS[$reason])) {
      throw new \InvalidArgumentException('Выберите причину жалобы из списка.');
    }
    $note = trim($note);
    if (mb_strlen($note) > self::MAX_TEXT_LENGTH) {
      throw new \InvalidArgumentException(sprintf('Текст жалобы не должен превышать %d символов.', self::MAX_TEXT_LENGTH));
    }
    if ($this->isNoteRequired($reason) && $note === '') {
      throw new \InvalidArgumentException('Опишите ситуацию: для причины «Другое» нужен комментарий.');
    }
    if ($uid <= 0) {
      throw new \RuntimeException('Жалобы могут отправлять только зарегистрированные читатели.');
    }
    if ($topic->bundle() !== 'forum_topic') {
      throw new \RuntimeException('Жаловаться можно только на темы форума.');
    }
    if ((int) $topic->getOwnerId() === $uid) {
      throw new \RuntimeException('На свою тему жаловаться нельзя.');
    }
    if (!$topic->isPublished()) {
      throw new \RuntimeException('Тема уже скрыта модератором, жалоба не нужна.');
    }
    $topicId = (int) $topic->id();
    if ($this->hasPendingForumReport($topicId, $uid)) {
      throw new \RuntimeException('Вы уже жаловались на эту тему. Модератор проверит её.');
    }

    $storage = $this->entityTypeManager->getStorage('forum_report');
    /** @var \Drupal\astro_moderation\Entity\ForumReportInterface $report */
    $report = $storage->create([
      'node' => $topicId,
      'uid' => $uid,
      'reason' => $reason,
      'note' => $note,
      'status' => ForumReportInterface::STATUS_NEW,
    ]);
    $report->save();

    return $report;
  }

  /**
   * {@inheritdoc}
   */
  public function hasPendingForumReport(int $topicId, int $uid): bool {
    if ($topicId <= 0 || $uid <= 0) {
      return FALSE;
    }

    $count = $this->entityTypeManager->getStorage('forum_report')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('node', $topicId)
      ->condition('uid', $uid)
      ->condition('status', ForumReportInterface::STATUS_NEW)
      ->count()
      ->execute();

    return (int) $count > 0;
  }

  /**
   * {@inheritdoc}
   */
  public function hideForumTopic(ForumReportInterface $report, string $reason): void {
    $reason = trim($reason);
    if ($reason === '') {
      throw new \InvalidArgumentException('Укажите причину скрытия темы.');
    }
    if (mb_strlen($reason) > self::MAX_TEXT_LENGTH) {
      throw new \InvalidArgumentException(sprintf('Причина скрытия не должна превышать %d символов.', self::MAX_TEXT_LENGTH));
    }

    $topic = $report->getTopic();
    if (!$topic instanceof NodeInterface || $topic->bundle() !== 'forum_topic') {
      throw new \RuntimeException('Тема не найдена: возможно, она уже удалена.');
    }

    $moderatorId = (int) $this->currentUser->id();
    $topic->setUnpublished();
    $topic->save();

    $this->resolveForumReport($report, $reason, $moderatorId);
    $this->resolveOtherNewForumReports((int) $topic->id(), (int) $report->id(), $reason, $moderatorId);

    $this->writeLog(
      ModerationLogInterface::ACTION_FORUM_TOPIC_HIDDEN,
      'forum_topic',
      (int) $topic->id(),
      $reason,
    );

    $title = trim((string) $topic->label());
    $this->notifyUser(
      (int) $topic->getOwnerId(),
      'forum',
      'Тема форума скрыта модератором',
      sprintf('Ваша тема «%s» скрыта модератором. Причина: %s.', $title, $reason),
      '/node/' . $topic->id(),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function restoreForumTopic(ForumReportInterface $report, string $reason = ''): void {
    $reason = trim($reason);
    if (mb_strlen($reason) > self::MAX_TEXT_LENGTH) {
      throw new \InvalidArgumentException(sprintf('Причина восстановления не должна превышать %d символов.', self::MAX_TEXT_LENGTH));
    }
    $logReason = $reason !== '' ? $reason : self::DEFAULT_RESTORE_TOPIC_REASON;

    $topic = $report->getTopic();
    if (!$topic instanceof NodeInterface || $topic->bundle() !== 'forum_topic') {
      throw new \RuntimeException('Тема не найдена: возможно, она уже удалена.');
    }

    $moderatorId = (int) $this->currentUser->id();
    $topic->setPublished();
    $topic->save();

    if ($report->getStatus() !== ForumReportInterface::STATUS_REJECTED) {
      $this->resolveForumReport($report, $logReason, $moderatorId);
    }
    $this->writeLog(
      ModerationLogInterface::ACTION_FORUM_TOPIC_RESTORED,
      'forum_topic',
      (int) $topic->id(),
      $logReason,
    );

    $title = trim((string) $topic->label());
    $this->notifyUser(
      (int) $topic->getOwnerId(),
      'forum',
      'Тема форума восстановлена',
      sprintf('Ваша тема «%s» снова доступна на форуме.', $title),
      '/node/' . $topic->id(),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function rejectForumReport(ForumReportInterface $report, string $note = ''): void {
    $note = trim($note);
    if (mb_strlen($note) > self::MAX_TEXT_LENGTH) {
      throw new \InvalidArgumentException(sprintf('Комментарий к решению не должен превышать %d символов.', self::MAX_TEXT_LENGTH));
    }
    if ($report->getStatus() !== ForumReportInterface::STATUS_NEW) {
      throw new \RuntimeException('Жалоба уже рассмотрена.');
    }

    $report->set('status', ForumReportInterface::STATUS_REJECTED);
    $report->set('moderator', (int) $this->currentUser->id());
    $report->set('resolution_note', $note);
    $report->save();

    $this->writeLog(
      ModerationLogInterface::ACTION_FORUM_REPORT_REJECTED,
      'forum_report',
      (int) $report->id(),
      $note,
    );
  }

  /**
   * {@inheritdoc}
   */
  public function canBlockUser(int $uid): bool {
    if ($uid <= 0) {
      return FALSE;
    }
    $user = $this->entityTypeManager->getStorage('user')->load($uid);
    if (!$user instanceof UserInterface) {
      return FALSE;
    }
    if ((int) $this->currentUser->id() === $uid) {
      return FALSE;
    }
    if ((int) $user->id() === 1 || $user->hasRole('administrator')) {
      return FALSE;
    }

    return $user->isActive();
  }

  /**
   * {@inheritdoc}
   */
  public function blockUser(int $uid, string $reason): void {
    $reason = trim($reason);
    if ($reason === '') {
      $reason = self::DEFAULT_BLOCK_REASON;
    }
    if (mb_strlen($reason) > self::MAX_TEXT_LENGTH) {
      throw new \InvalidArgumentException(sprintf('Причина блокировки не должна превышать %d символов.', self::MAX_TEXT_LENGTH));
    }

    $user = $this->entityTypeManager->getStorage('user')->load($uid);
    if (!$user instanceof UserInterface) {
      throw new \RuntimeException('Пользователь не найден.');
    }
    if ((int) $this->currentUser->id() === (int) $user->id()) {
      throw new \RuntimeException('Нельзя заблокировать самого себя.');
    }
    if ((int) $user->id() === 1 || $user->hasRole('administrator')) {
      throw new \RuntimeException('Нельзя заблокировать администратора.');
    }
    if (!$user->isActive()) {
      throw new \RuntimeException('Пользователь уже заблокирован.');
    }

    $user->block();
    $user->save();

    $this->writeLog(
      ModerationLogInterface::ACTION_USER_BLOCKED,
      'user',
      (int) $user->id(),
      $reason,
    );

    $this->notifyUser(
      (int) $user->id(),
      'system',
      'Аккаунт заблокирован',
      sprintf('Ваш аккаунт заблокирован модератором. Причина: %s.', $reason),
      '',
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getForumTopicData(NodeInterface $topic, int $length = 220): array {
    $id = (int) $topic->id();
    $title = trim((string) $topic->label());

    $author = $topic->getOwner();
    $authorName = '';
    $authorId = (int) $topic->getOwnerId();
    $authorUrl = NULL;
    if ($author instanceof UserInterface) {
      $authorName = trim((string) $author->getDisplayName());
      if ($authorId > 0) {
        $authorUrl = Url::fromRoute('entity.user.canonical', ['user' => $authorId]);
      }
    }
    elseif ($authorId > 0) {
      $authorName = 'Пользователь удалён';
    }
    if ($authorName === '') {
      $authorName = 'Аноним';
    }

    $url = NULL;
    try {
      $url = $topic->toUrl('canonical');
    }
    catch (\Throwable) {
      $url = NULL;
    }

    $category = '';
    if ($topic->hasField('field_forum_category') && !$topic->get('field_forum_category')->isEmpty()) {
      $term = $topic->get('field_forum_category')->entity;
      if ($term instanceof EntityInterface) {
        $category = trim((string) $term->label());
      }
    }

    $raw = '';
    if ($topic->hasField('field_forum_body')) {
      $raw = (string) ($topic->get('field_forum_body')->value ?? '');
    }
    $text = trim((string) preg_replace('/\s+/u', ' ', strip_tags($raw)));
    if ($length > 0 && mb_strlen($text) > $length) {
      $text = rtrim(mb_substr($text, 0, $length - 3)) . '...';
    }

    return [
      'id' => $id,
      'title' => $title,
      'url' => $url,
      'author_name' => $authorName,
      'author_id' => $authorId,
      'author_url' => $authorUrl,
      'excerpt' => $text,
      'category' => $category,
      'created' => (int) $topic->getCreatedTime(),
      'published' => $topic->isPublished(),
      'exists' => TRUE,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function createContestReport(NodeInterface $entry, int $uid, string $reason, string $note = ''): ContestReportInterface {
    $reason = trim($reason);
    if (!isset(self::REASON_LABELS[$reason])) {
      throw new \InvalidArgumentException('Выберите причину жалобы из списка.');
    }
    $note = trim($note);
    if (mb_strlen($note) > self::MAX_TEXT_LENGTH) {
      throw new \InvalidArgumentException(sprintf('Текст жалобы не должен превышать %d символов.', self::MAX_TEXT_LENGTH));
    }
    if ($this->isNoteRequired($reason) && $note === '') {
      throw new \InvalidArgumentException('Опишите ситуацию: для причины «Другое» нужен комментарий.');
    }
    if ($uid <= 0) {
      throw new \RuntimeException('Жалобы могут отправлять только зарегистрированные читатели.');
    }
    if ($entry->bundle() !== 'contest_entry') {
      throw new \RuntimeException('Жаловаться можно только на работы конкурса.');
    }
    if ($this->getEntryAuthorId($entry) === $uid) {
      throw new \RuntimeException('На свою работу жаловаться нельзя.');
    }
    $status = (string) ($entry->hasField('field_entry_status') ? ($entry->get('field_entry_status')->value ?? '') : '');
    if ($status === 'disqualified') {
      throw new \RuntimeException('Работа дисквалифицирована, жалоба не нужна.');
    }
    if ($status !== 'published' || !$entry->isPublished()) {
      throw new \RuntimeException('Работа скрыта модератором, жалоба не нужна.');
    }
    $entryId = (int) $entry->id();
    if ($this->hasPendingContestReport($entryId, $uid)) {
      throw new \RuntimeException('Вы уже жаловались на эту работу. Модератор проверит её.');
    }

    $storage = $this->entityTypeManager->getStorage('contest_report');
    /** @var \Drupal\astro_moderation\Entity\ContestReportInterface $report */
    $report = $storage->create([
      'entry' => $entryId,
      'uid' => $uid,
      'reason' => $reason,
      'note' => $note,
      'status' => ContestReportInterface::STATUS_NEW,
    ]);
    $report->save();

    return $report;
  }

  /**
   * {@inheritdoc}
   */
  public function hasPendingContestReport(int $entryId, int $uid): bool {
    if ($entryId <= 0 || $uid <= 0) {
      return FALSE;
    }

    $count = $this->entityTypeManager->getStorage('contest_report')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('entry', $entryId)
      ->condition('uid', $uid)
      ->condition('status', ContestReportInterface::STATUS_NEW)
      ->count()
      ->execute();

    return (int) $count > 0;
  }

  /**
   * {@inheritdoc}
   */
  public function hideContestEntry(ContestReportInterface $report, string $reason): void {
    $reason = trim($reason);
    if ($reason === '') {
      throw new \InvalidArgumentException('Укажите причину скрытия работы.');
    }
    if (mb_strlen($reason) > self::MAX_TEXT_LENGTH) {
      throw new \InvalidArgumentException(sprintf('Причина скрытия не должна превышать %d символов.', self::MAX_TEXT_LENGTH));
    }

    $entry = $report->getEntry();
    if (!$entry instanceof NodeInterface || $entry->bundle() !== 'contest_entry') {
      throw new \RuntimeException('Работа не найдена: возможно, она уже удалена.');
    }

    $moderatorId = (int) $this->currentUser->id();
    $this->setEntryStatus($entry, 'rejected', $reason);

    $this->resolveContestReport($report, $reason, $moderatorId);
    $this->resolveOtherNewContestReports((int) $entry->id(), (int) $report->id(), $reason, $moderatorId);

    $this->writeLog(
      ModerationLogInterface::ACTION_CONTEST_ENTRY_REJECTED,
      'contest_entry',
      (int) $entry->id(),
      $reason,
    );

    $data = $this->getContestEntryData($entry, 0);
    $this->notifyUser(
      $data['author_id'],
      'contest',
      'Работа отклонена модератором',
      $this->contestNotifyBody($data, 'отклонена модератором', $reason),
      '/node/' . $entry->id(),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function restoreContestEntry(ContestReportInterface $report, string $reason = ''): void {
    $reason = trim($reason);
    if (mb_strlen($reason) > self::MAX_TEXT_LENGTH) {
      throw new \InvalidArgumentException(sprintf('Причина восстановления не должна превышать %d символов.', self::MAX_TEXT_LENGTH));
    }
    $logReason = $reason !== '' ? $reason : self::DEFAULT_RESTORE_CONTEST_REASON;

    $entry = $report->getEntry();
    if (!$entry instanceof NodeInterface || $entry->bundle() !== 'contest_entry') {
      throw new \RuntimeException('Работа не найдена: возможно, она уже удалена.');
    }

    $moderatorId = (int) $this->currentUser->id();
    $this->setEntryStatus($entry, 'published', '');

    if ($report->getStatus() !== ContestReportInterface::STATUS_REJECTED) {
      $this->resolveContestReport($report, $logReason, $moderatorId);
    }
    $this->writeLog(
      ModerationLogInterface::ACTION_CONTEST_ENTRY_PUBLISHED,
      'contest_entry',
      (int) $entry->id(),
      $logReason,
    );

    $data = $this->getContestEntryData($entry, 0);
    $this->notifyUser(
      $data['author_id'],
      'contest',
      'Работа восстановлена',
      $this->contestNotifyBody($data, 'снова опубликована', ''),
      '/node/' . $entry->id(),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function disqualifyContestEntry(ContestReportInterface $report, string $reason): void {
    $reason = trim($reason);
    if ($reason === '') {
      throw new \InvalidArgumentException('Укажите причину дисквалификации работы.');
    }
    if (mb_strlen($reason) > self::MAX_TEXT_LENGTH) {
      throw new \InvalidArgumentException(sprintf('Причина дисквалификации не должна превышать %d символов.', self::MAX_TEXT_LENGTH));
    }

    $entry = $report->getEntry();
    if (!$entry instanceof NodeInterface || $entry->bundle() !== 'contest_entry') {
      throw new \RuntimeException('Работа не найдена: возможно, она уже удалена.');
    }

    $moderatorId = (int) $this->currentUser->id();
    $this->setEntryStatus($entry, 'disqualified', $reason);

    $this->resolveContestReport($report, $reason, $moderatorId);
    $this->resolveOtherNewContestReports((int) $entry->id(), (int) $report->id(), $reason, $moderatorId);

    $this->writeLog(
      ModerationLogInterface::ACTION_CONTEST_ENTRY_DISQUALIFIED,
      'contest_entry',
      (int) $entry->id(),
      $reason,
    );

    $data = $this->getContestEntryData($entry, 0);
    $this->notifyUser(
      $data['author_id'],
      'contest',
      'Работа дисквалифицирована',
      $this->contestNotifyBody($data, 'дисквалифицирована', $reason),
      '/node/' . $entry->id(),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function rejectContestReport(ContestReportInterface $report, string $note = ''): void {
    $note = trim($note);
    if (mb_strlen($note) > self::MAX_TEXT_LENGTH) {
      throw new \InvalidArgumentException(sprintf('Комментарий к решению не должен превышать %d символов.', self::MAX_TEXT_LENGTH));
    }
    if ($report->getStatus() !== ContestReportInterface::STATUS_NEW) {
      throw new \RuntimeException('Жалоба уже рассмотрена.');
    }

    $report->set('status', ContestReportInterface::STATUS_REJECTED);
    $report->set('moderator', (int) $this->currentUser->id());
    $report->set('resolution_note', $note);
    $report->save();

    $this->writeLog(
      ModerationLogInterface::ACTION_CONTEST_REPORT_REJECTED,
      'contest_report',
      (int) $report->id(),
      $note,
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getContestEntryData(NodeInterface $entry, int $length = 220): array {
    $id = (int) $entry->id();
    $title = trim((string) $entry->label());
    $authorId = $this->getEntryAuthorId($entry);

    $author = $authorId > 0 ? $this->entityTypeManager->getStorage('user')->load($authorId) : NULL;
    $authorName = '';
    $authorUrl = NULL;
    if ($author instanceof UserInterface) {
      $authorName = trim((string) $author->getDisplayName());
      $authorUrl = Url::fromRoute('entity.user.canonical', ['user' => $authorId]);
    }
    elseif ($authorId > 0) {
      $authorName = 'Пользователь удалён';
    }
    if ($authorName === '') {
      $authorName = 'Аноним';
    }

    $url = NULL;
    try {
      $url = $entry->toUrl('canonical');
    }
    catch (\Throwable) {
      $url = NULL;
    }

    $fieldLabel = function (string $field) use ($entry): string {
      if (!$entry->hasField($field) || $entry->get($field)->isEmpty()) {
        return '';
      }
      $entity = $entry->get($field)->entity;

      return $entity instanceof EntityInterface ? trim((string) $entity->label()) : '';
    };

    $status = (string) ($entry->hasField('field_entry_status') ? ($entry->get('field_entry_status')->value ?? '') : '');
    $statusLabels = [
      'published' => 'Работа опубликована',
      'rejected' => 'Работа скрыта',
      'disqualified' => 'Работа дисквалифицирована',
      'moderation' => 'На модерации',
      'draft' => 'Черновик',
    ];

    $raw = '';
    if ($entry->hasField('field_description')) {
      $raw = (string) ($entry->get('field_description')->value ?? '');
    }
    $text = trim((string) preg_replace('/\s+/u', ' ', strip_tags($raw)));
    if ($length > 0 && mb_strlen($text) > $length) {
      $text = rtrim(mb_substr($text, 0, $length - 3)) . '...';
    }

    return [
      'id' => $id,
      'title' => $title,
      'url' => $url,
      'author_id' => $authorId,
      'author_name' => $authorName,
      'author_url' => $authorUrl,
      'excerpt' => $text,
      'contest_title' => $fieldLabel('field_contest'),
      'nomination' => $fieldLabel('field_nomination'),
      'age_category' => $fieldLabel('field_age_category'),
      'status' => $status,
      'status_label' => $statusLabels[$status] ?? 'Статус не задан',
      'public' => $status === 'published' && $entry->isPublished(),
      'created' => (int) $entry->getCreatedTime(),
      'exists' => TRUE,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getCommentData(CommentInterface $comment, int $length = 220): array {
    $id = (int) $comment->id();

    $author = $comment->getOwner();
    $authorName = '';
    $authorUrl = NULL;
    if ($author instanceof UserInterface) {
      $authorName = trim((string) $author->getDisplayName());
      if ((int) $author->id() > 0) {
        $authorUrl = Url::fromRoute('entity.user.canonical', ['user' => $author->id()]);
      }
    }
    elseif ((int) $comment->getOwnerId() > 0) {
      // Автор зарегистрирован, но пользователь удалён.
      $authorName = 'Пользователь удалён';
    }
    if ($authorName === '') {
      $authorName = trim((string) $comment->getAuthorName());
    }
    if ($authorName === '') {
      $authorName = 'Аноним';
    }

    $nodeTitle = '';
    $url = NULL;
    $entity = $comment->getCommentedEntity();
    if ($entity instanceof EntityInterface) {
      $nodeTitle = trim((string) $entity->label());
      try {
        $url = $entity->toUrl('canonical', ['fragment' => 'comment-' . $id]);
      }
      catch (\Throwable) {
        $url = NULL;
      }
    }
    if ($url === NULL) {
      try {
        $url = $comment->permalink();
      }
      catch (\Throwable) {
        $url = NULL;
      }
    }

    $raw = '';
    if ($comment->hasField('comment_body')) {
      $raw = (string) ($comment->get('comment_body')->value ?? '');
    }
    $text = trim((string) preg_replace('/\s+/u', ' ', strip_tags($raw)));
    if ($length > 0 && mb_strlen($text) > $length) {
      $text = rtrim(mb_substr($text, 0, $length - 3)) . '...';
    }

    return [
      'id' => $id,
      'author_id' => (int) $comment->getOwnerId(),
      'author_name' => $authorName,
      'author_url' => $authorUrl,
      'excerpt' => $text,
      'node_title' => $nodeTitle,
      'url' => $url,
      'created' => $comment->getCreatedTime(),
      'published' => $comment->isPublished(),
      'exists' => TRUE,
    ];
  }

  /**
   * Закрывает жалобу как решённую и запоминает решение модератора.
   */
  private function resolveReport(CommentReportInterface $report, string $note, int $moderatorId): void {
    $report->set('status', CommentReportInterface::STATUS_RESOLVED);
    $report->set('moderator', $moderatorId);
    $report->set('resolution_note', $note);
    $report->save();
  }

  /**
   * Закрывает остальные новые жалобы на тот же комментарий.
   */
  private function resolveOtherNewReports(int $commentId, int $currentReportId, string $note, int $moderatorId): void {
    if ($commentId <= 0) {
      return;
    }

    $storage = $this->entityTypeManager->getStorage('comment_report');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('comment', $commentId)
      ->condition('status', CommentReportInterface::STATUS_NEW)
      ->condition('id', $currentReportId, '<>')
      ->execute();
    if (empty($ids)) {
      return;
    }

    foreach ($storage->loadMultiple($ids) as $other) {
      if ($other instanceof CommentReportInterface && $other->getStatus() === CommentReportInterface::STATUS_NEW) {
        $this->resolveReport($other, $note, $moderatorId);
      }
    }
  }

  /**
   * Добавляет запись в журнал модерации.
   */
  private function writeLog(string $action, string $targetType, int $targetId, string $reason): void {
    $storage = $this->entityTypeManager->getStorage('moderation_log');
    /** @var \Drupal\astro_moderation\Entity\ModerationLogInterface $log */
    $log = $storage->create([
      'uid' => (int) $this->currentUser->id(),
      'action' => $action,
      'target_type' => $targetType,
      'target_id' => $targetId,
      'reason' => $reason,
    ]);
    $log->save();
  }

  /**
   * Уведомляет автора комментария, если astro_notify доступен.
   *
   * Ошибка уведомления не должна отменять решение модератора: пишем
   * предупреждение в лог и продолжаем.
   */
  private function notifyCommentAuthor(CommentInterface $comment, string $title, string $body): void {
    if ($this->notificationManager === NULL) {
      return;
    }

    $uid = (int) $comment->getOwnerId();
    if ($uid <= 0) {
      // Анонимным авторам уведомления некуда доставлять.
      return;
    }

    $link = '';
    $entity = $comment->getCommentedEntity();
    if ($entity instanceof NodeInterface) {
      // Ссылка ведёт на комментарий в обсуждении: /node/{nid}#comment-{cid}.
      $link = '/node/' . $entity->id() . '#comment-' . $comment->id();
    }

    try {
      $this->notificationManager->create($uid, 'comment', $title, $body, $link);
    }
    catch (\Throwable $e) {
      $this->logger->warning('Не удалось создать уведомление автору комментария @cid: @message', [
        '@cid' => $comment->id(),
        '@message' => $e->getMessage(),
      ]);
    }
  }


  /**
   * Закрывает жалобу на тему как решённую.
   */
  private function resolveForumReport(ForumReportInterface $report, string $note, int $moderatorId): void {
    $report->set('status', ForumReportInterface::STATUS_RESOLVED);
    $report->set('moderator', $moderatorId);
    $report->set('resolution_note', $note);
    $report->save();
  }

  /**
   * Закрывает остальные новые жалобы на ту же тему.
   */
  private function resolveOtherNewForumReports(int $topicId, int $currentReportId, string $note, int $moderatorId): void {
    if ($topicId <= 0) {
      return;
    }

    $storage = $this->entityTypeManager->getStorage('forum_report');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('node', $topicId)
      ->condition('status', ForumReportInterface::STATUS_NEW)
      ->condition('id', $currentReportId, '<>')
      ->execute();
    if (empty($ids)) {
      return;
    }

    foreach ($storage->loadMultiple($ids) as $other) {
      if ($other instanceof ForumReportInterface && $other->getStatus() === ForumReportInterface::STATUS_NEW) {
        $this->resolveForumReport($other, $note, $moderatorId);
      }
    }
  }

  /**
   * Создаёт уведомление пользователю, если astro_notify доступен.
   */
  private function notifyUser(int $uid, string $category, string $title, string $body, string $link = ''): void {
    if ($this->notificationManager === NULL || $uid <= 0) {
      return;
    }

    try {
      $this->notificationManager->create($uid, $category, $title, $body, $link);
    }
    catch (\Throwable $e) {
      $this->logger->warning('Не удалось создать уведомление пользователю @uid: @message', [
        '@uid' => $uid,
        '@message' => $e->getMessage(),
      ]);
    }
  }


  /**
   * Автор работы: field_user_author, иначе владелец узла.
   */
  private function getEntryAuthorId(NodeInterface $entry): int {
    if ($entry->hasField('field_user_author') && !$entry->get('field_user_author')->isEmpty()) {
      $target = $entry->get('field_user_author')->target_id;
      if ($target !== NULL && $target !== '') {
        return (int) $target;
      }
    }

    return (int) $entry->getOwnerId();
  }

  /**
   * Меняет статус работы и (при наличии поля) причину отказа.
   */
  private function setEntryStatus(NodeInterface $entry, string $status, string $reason): void {
    if (!$entry->hasField('field_entry_status')) {
      throw new \RuntimeException('У работы нет поля статуса.');
    }
    $entry->set('field_entry_status', $status);
    if ($entry->hasField('field_reject_reason')) {
      $entry->set('field_reject_reason', $status === 'published' ? '' : $reason);
    }
    $entry->save();
  }

  /**
   * Текст уведомления автору работы по конкурсу.
   */
  private function contestNotifyBody(array $data, string $what, string $reason): string {
    $contest = $data['contest_title'] !== '' ? ' на конкурсе «' . $data['contest_title'] . '»' : '';
    $body = sprintf('Ваша работа «%s»%s %s.', $data['title'], $contest, $what);
    if ($reason !== '') {
      $body .= sprintf(' Причина: %s.', $reason);
    }

    return $body;
  }

  /**
   * Закрывает жалобу на работу как решённую.
   */
  private function resolveContestReport(ContestReportInterface $report, string $note, int $moderatorId): void {
    $report->set('status', ContestReportInterface::STATUS_RESOLVED);
    $report->set('moderator', $moderatorId);
    $report->set('resolution_note', $note);
    $report->save();
  }

  /**
   * Закрывает остальные новые жалобы на ту же работу.
   */
  private function resolveOtherNewContestReports(int $entryId, int $currentReportId, string $note, int $moderatorId): void {
    if ($entryId <= 0) {
      return;
    }

    $storage = $this->entityTypeManager->getStorage('contest_report');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('entry', $entryId)
      ->condition('status', ContestReportInterface::STATUS_NEW)
      ->condition('id', $currentReportId, '<>')
      ->execute();
    if (empty($ids)) {
      return;
    }

    foreach ($storage->loadMultiple($ids) as $other) {
      if ($other instanceof ContestReportInterface && $other->getStatus() === ContestReportInterface::STATUS_NEW) {
        $this->resolveContestReport($other, $note, $moderatorId);
      }
    }
  }

}
