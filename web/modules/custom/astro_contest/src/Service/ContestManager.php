<?php

declare(strict_types=1);

namespace Drupal\astro_contest\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Url;
use Drupal\file\FileInterface;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;

/**
 * Общие данные и операции конкурсов: настройки, статусы, сроки, заявки.
 *
 * Здесь живут правила приёма работ, состояния голосования и жюри, выборки
 * работ, уведомления и запись в журнал модерации. Голоса считает
 * ContestVoteManager, оценки жюри - ContestJuryManager, итоги - ContestResults.
 */
final class ContestManager {

  public const BUNDLE_CONTEST = 'contest';
  public const BUNDLE_ENTRY = 'contest_entry';
  public const SETTINGS_NAME = 'astro_contest.settings';

  public const CONTEST_STATUSES = ['plan', 'priem', 'golosovanie', 'itogi', 'arkhiv'];
  public const ENTRY_STATUSES = ['draft', 'moderation', 'published', 'rejected', 'disqualified'];

  public const CONTEST_STATUS_LABELS = [
    'plan' => 'Планируется',
    'priem' => 'Приём работ',
    'golosovanie' => 'Голосование',
    'itogi' => 'Итоги',
    'arkhiv' => 'Архив',
  ];

  public const ENTRY_STATUS_LABELS = [
    'draft' => 'Черновик',
    'moderation' => 'На модерации',
    'published' => 'Опубликована',
    'rejected' => 'Отклонена',
    'disqualified' => 'Дисквалифицирована',
  ];

  public const MODEL_LABELS = [
    'zhuri' => 'Жюри',
    'golosovanie' => 'Голосование',
    'smeshannaya' => 'Смешанная',
  ];

  /**
   * Действия журнала модерации, которые пишет модуль.
   */
  public const LOG_ENTRY_PUBLISHED = 'contest_entry_published';
  public const LOG_ENTRY_REJECTED = 'contest_entry_rejected';
  public const LOG_ENTRY_DISQUALIFIED = 'contest_entry_disqualified';
  public const LOG_RESULTS_PUBLISHED = 'contest_results_published';
  public const LOG_VOTE_CHANGED = 'contest_vote_changed';
  public const LOG_VOTE_ANNULLED = 'contest_vote_annulled';

  /**
   * Базовые критерии, если не заданы ни в конкурсе, ни в настройках.
   */
  private const FALLBACK_CRITERIA = "Соответствие теме|10\nОригинальность|10\nКачество исполнения|10";

  /**
   * Кэш меток терминов в пределах запроса.
   *
   * @var array<int, string>
   */
  private array $termNames = [];

  /**
   * Кэш загруженных пользователей.
   *
   * @var array<int, \Drupal\user\UserInterface|null>
   */
  private array $users = [];

  /**
   * Конструктор сервиса.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly Connection $database,
    private readonly TimeInterface $time,
    private readonly AccountProxyInterface $currentUser,
    private readonly LoggerChannelInterface $logger,
    private readonly ?object $notifications = NULL,
  ) {}

  /**
   * Настройки конкурсов с fallback-значениями.
   *
   * @return array<string, mixed>
   *   Нормализованные настройки.
   */
  public function settings(): array {
    $defaults = [
      'jury_weight' => 60,
      'vote_weight' => 40,
      'vote_min_account_age_hours' => 0,
      'vote_change_limit' => 10,
      'vote_change_window' => 3600,
      'default_criteria' => self::FALLBACK_CRITERIA,
      'entry_max_length' => 10000,
      'entry_max_file_mb' => 15,
      'entry_limit_per_contest' => 3,
    ];
    $raw = $this->configFactory->get(self::SETTINGS_NAME)->get();
    $raw = is_array($raw) ? $raw : [];
    $settings = array_merge($defaults, $raw);

    $settings['jury_weight'] = max(0, min(100, (int) $settings['jury_weight']));
    $settings['vote_weight'] = max(0, min(100, (int) $settings['vote_weight']));
    if ($settings['jury_weight'] === 0 && $settings['vote_weight'] === 0) {
      $settings['jury_weight'] = $defaults['jury_weight'];
      $settings['vote_weight'] = $defaults['vote_weight'];
    }
    $settings['vote_min_account_age_hours'] = max(0, (int) $settings['vote_min_account_age_hours']);
    $settings['vote_change_limit'] = max(0, (int) $settings['vote_change_limit']);
    $settings['vote_change_window'] = max(60, (int) $settings['vote_change_window']);
    $settings['default_criteria'] = trim((string) $settings['default_criteria']);
    if ($settings['default_criteria'] === '') {
      $settings['default_criteria'] = self::FALLBACK_CRITERIA;
    }
    $settings['entry_max_length'] = max(1, (int) $settings['entry_max_length']);
    $settings['entry_max_file_mb'] = max(1, (int) $settings['entry_max_file_mb']);
    $settings['entry_limit_per_contest'] = max(0, (int) $settings['entry_limit_per_contest']);

    return $settings;
  }

  /**
   * Конкурс ли это.
   */
  public function isContest(NodeInterface $node): bool {
    return $node->bundle() === self::BUNDLE_CONTEST;
  }

  /**
   * Работа конкурса ли это.
   */
  public function isEntry(NodeInterface $node): bool {
    return $node->bundle() === self::BUNDLE_ENTRY;
  }

  /**
   * Статус конкурса (plan/priem/golosovanie/itogi/arkhiv).
   */
  public function contestStatus(NodeInterface $contest): string {
    if (!$contest->hasField('field_contest_status')) {
      return '';
    }
    $value = (string) ($contest->get('field_contest_status')->value ?? '');
    return in_array($value, self::CONTEST_STATUSES, TRUE) ? $value : '';
  }

  /**
   * Статус работы. Пустое поле трактуем как «На модерации».
   */
  public function entryStatus(NodeInterface $entry): string {
    $value = '';
    if ($entry->hasField('field_entry_status')) {
      $value = (string) ($entry->get('field_entry_status')->value ?? '');
    }
    return in_array($value, self::ENTRY_STATUSES, TRUE) ? $value : 'moderation';
  }

  /**
   * Модель оценки конкурса: zhuri/golosovanie/smeshannaya.
   */
  public function contestModel(NodeInterface $contest): string {
    if (!$contest->hasField('field_model')) {
      return '';
    }
    $value = (string) ($contest->get('field_model')->value ?? '');
    return isset(self::MODEL_LABELS[$value]) ? $value : '';
  }

  /**
   * Подпись статуса конкурса.
   */
  public function contestStatusLabel(string $status): string {
    return self::CONTEST_STATUS_LABELS[$status] ?? $status;
  }

  /**
   * Подпись статуса работы.
   */
  public function entryStatusLabel(string $status): string {
    return self::ENTRY_STATUS_LABELS[$status] ?? $status;
  }

  /**
   * Подпись модели оценки.
   */
  public function modelLabel(string $model): string {
    return self::MODEL_LABELS[$model] ?? $model;
  }

  /**
   * Разбирает диапазон дат поля (daterange или datetime).
   *
   * Drupal хранит значения datetime в UTC. Дата без времени трактуется как
   * московская: начало - 00:00:00, конец - 23:59:59 Europe/Moscow.
   *
   * @return array{start: int|null, end: int|null, start_label: string, end_label: string, label: string, has_dates: bool, is_period: bool}
   *   Границы и подписи.
   */
  public function dateRange(NodeInterface $node, string $field): array {
    $empty = [
      'start' => NULL,
      'end' => NULL,
      'start_label' => '',
      'end_label' => '',
      'label' => '',
      'has_dates' => FALSE,
      'is_period' => FALSE,
    ];
    if (!$node->hasField($field) || $node->get($field)->isEmpty()) {
      return $empty;
    }
    $item = $node->get($field)->first();
    if ($item === NULL) {
      return $empty;
    }
    $values = $node->get($field)->getValue();
    $first = is_array($values[0] ?? NULL) ? $values[0] : [];
    $startRaw = trim((string) ($item->value ?? ($first['value'] ?? '')));
    $endRaw = trim((string) ($item->end_value ?? ($first['end_value'] ?? '')));

    $start = $this->parseDateBoundary($startRaw, FALSE);
    $end = $this->parseDateBoundary($endRaw, TRUE);
    $startLabel = $start !== NULL ? $this->formatTimestamp($start) : '';
    $endLabel = $end !== NULL ? $this->formatTimestamp($end) : '';

    $label = '';
    if ($start !== NULL && $end !== NULL) {
      $label = $startLabel . ' - ' . $endLabel;
    }
    elseif ($start !== NULL) {
      $label = $startLabel;
    }
    elseif ($end !== NULL) {
      $label = $endLabel;
    }

    return [
      'start' => $start,
      'end' => $end,
      'start_label' => $startLabel,
      'end_label' => $endLabel,
      'label' => $label,
      'has_dates' => $start !== NULL || $end !== NULL,
      'is_period' => $endRaw !== '',
    ];
  }

  /**
   * Одиночная дата поля (datetime): timestamp или NULL.
   */
  public function dateValue(NodeInterface $node, string $field): ?int {
    $range = $this->dateRange($node, $field);
    return $range['start'] ?? $range['end'];
  }

  /**
   * Разбирает строку даты в timestamp.
   */
  private function parseDateBoundary(string $raw, bool $isEnd): ?int {
    if ($raw === '') {
      return NULL;
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) === 1) {
      $moscow = new \DateTimeZone('Europe/Moscow');
      $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $raw, $moscow);
      if ($dt === FALSE || $dt->format('Y-m-d') !== $raw) {
        return NULL;
      }
      if ($isEnd) {
        $dt = $dt->setTime(23, 59, 59);
      }
      return $dt->getTimestamp();
    }
    try {
      $dt = new \DateTimeImmutable($raw, new \DateTimeZone('UTC'));
    }
    catch (\Throwable) {
      return NULL;
    }
    return $dt->getTimestamp();
  }

  /**
   * Дата в Europe/Moscow: «10.02.2027» или «10.02.2027, 23:59».
   */
  public function formatTimestamp(int $timestamp, bool $withTime = FALSE): string {
    $dt = (new \DateTimeImmutable('@' . $timestamp))->setTimezone(new \DateTimeZone('Europe/Moscow'));
    return $dt->format($withTime ? 'd.m.Y, H:i' : 'd.m.Y');
  }

  /**
   * Состояние приёма заявок на конкурс.
   *
   * Приём открыт только при статусе priem и до окончания field_deadline
   * (если дата задана).
   *
   * @return array{open: bool, message: string, end_label: string, start_label: string, deadline: array}
   *   Состояние приёма.
   */
  public function entryAccepting(NodeInterface $contest): array {
    $status = $this->contestStatus($contest);
    $deadline = $this->dateRange($contest, 'field_deadline');
    $now = $this->time->getRequestTime();
    $result = [
      'open' => FALSE,
      'message' => '',
      'end_label' => $deadline['end_label'],
      'start_label' => $deadline['start_label'],
      'deadline' => $deadline,
    ];

    if ($status !== 'priem') {
      $result['message'] = match ($status) {
        'plan' => 'Приём заявок ещё не открыт.',
        'golosovanie' => 'Приём заявок завершён: идёт голосование.',
        'itogi' => 'Приём заявок завершён: итоги подведены.',
        'arkhiv' => 'Конкурс в архиве: приём заявок закрыт.',
        default => 'Приём заявок на этот конкурс закрыт.',
      };
      return $result;
    }
    if ($deadline['end'] !== NULL && $now > $deadline['end']) {
      $result['message'] = 'Приём заявок завершён ' . $deadline['end_label'] . '.';
      return $result;
    }

    $result['open'] = TRUE;
    $result['message'] = $deadline['end'] !== NULL
      ? 'Приём заявок открыт до ' . $deadline['end_label'] . '.'
      : 'Приём заявок открыт.';
    return $result;
  }

  /**
   * Конкурсы, принимающие заявки прямо сейчас.
   *
   * @return array<int, \Drupal\node\NodeInterface>
   *   Конкурсы с открытым приёмом; ключи - nid.
   */
  public function activeContests(): array {
    $storage = $this->entityTypeManager->getStorage('node');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', self::BUNDLE_CONTEST)
      ->condition('status', 1)
      ->condition('field_contest_status', 'priem')
      ->sort('created', 'DESC')
      ->execute();
    $contests = [];
    foreach ($storage->loadMultiple($ids) as $contest) {
      if ($contest instanceof NodeInterface && $this->entryAccepting($contest)['open']) {
        $contests[(int) $contest->id()] = $contest;
      }
    }
    return $contests;
  }

  /**
   * Состояние голосования на конкурсе.
   *
   * @return array<string, mixed>
   *   Модель, статус, период, флаги, код и сообщение причины.
   */
  public function votingState(NodeInterface $contest): array {
    $status = $this->contestStatus($contest);
    $model = $this->contestModel($contest);
    $period = $this->dateRange($contest, 'field_vote_period');
    $now = $this->time->getRequestTime();
    $allows = in_array($model, ['golosovanie', 'smeshannaya'], TRUE);

    $state = [
      'model' => $model,
      'model_label' => $this->modelLabel($model),
      'allows_voting' => $allows,
      'status' => $status,
      'status_label' => $this->contestStatusLabel($status),
      'active' => FALSE,
      'code' => '',
      'message' => '',
      'start' => $period['start'],
      'end' => $period['end'],
      'start_label' => $period['start_label'],
      'end_label' => $period['end_label'],
      'period_label' => $period['label'],
      'has_period' => $period['has_dates'],
    ];

    if (!$allows) {
      $state['code'] = 'model_zhuri';
      $state['message'] = 'На этом конкурсе голосование не проводится: работы оценивает жюри.';
      return $state;
    }
    if ($status === 'plan' || $status === 'priem' || $status === '') {
      $state['code'] = 'not_started';
      $state['message'] = 'Голосование ещё не началось.'
        . ($period['start_label'] !== '' ? ' Старт ' . $period['start_label'] . '.' : '');
      return $state;
    }
    if ($status === 'itogi' || $status === 'arkhiv') {
      $state['code'] = 'finished';
      $state['message'] = 'Голосование завершено. Итоги конкурса уже подведены.';
      return $state;
    }

    // Статус golosovanie: смотрим период.
    if ($period['start'] !== NULL && $now < $period['start']) {
      $state['code'] = 'not_started';
      $state['message'] = 'Голосование ещё не началось. Старт ' . $period['start_label'] . '.';
      return $state;
    }
    if ($period['end'] !== NULL && $now > $period['end']) {
      $state['code'] = 'finished';
      $state['message'] = 'Голосование завершено ' . $period['end_label'] . '.';
      return $state;
    }

    $state['active'] = TRUE;
    $state['code'] = 'active';
    $state['message'] = $period['end'] !== NULL
      ? 'Идёт голосование до ' . $period['end_label'] . '.'
      : 'Идёт голосование.';
    return $state;
  }

  /**
   * Можно ли ещё оценивать работы жюри (статус priem/golosovanie).
   */
  public function juryOpen(NodeInterface $contest): bool {
    return in_array($this->contestStatus($contest), ['plan', 'priem', 'golosovanie'], TRUE);
  }

  /**
   * Нужна ли слепая оценка: скрывать автора, возраст и профиль.
   *
   * Скрываем до подведения итогов (plan/priem/golosovanie), раскрываем после
   * itogi/arkhiv.
   */
  public function juryBlind(NodeInterface $contest): bool {
    if (!$contest->hasField('field_jury_blind') || empty($contest->get('field_jury_blind')->value)) {
      return FALSE;
    }
    return !in_array($this->contestStatus($contest), ['itogi', 'arkhiv'], TRUE);
  }

  /**
   * Номинации конкурса в порядке поля field_nominations.
   *
   * @return array<int, \Drupal\taxonomy\TermInterface>
   *   Термины; ключи - tid.
   */
  public function contestNominations(NodeInterface $contest): array {
    return $this->contestTerms($contest, 'field_nominations');
  }

  /**
   * Возрастные категории конкурса в порядке поля field_age_categories.
   *
   * @return array<int, \Drupal\taxonomy\TermInterface>
   *   Термины; ключи - tid.
   */
  public function contestAgeCategories(NodeInterface $contest): array {
    return $this->contestTerms($contest, 'field_age_categories');
  }

  /**
   * Термины из поля конкурса.
   *
   * @return array<int, \Drupal\taxonomy\TermInterface>
   *   Термины; ключи - tid.
   */
  private function contestTerms(NodeInterface $contest, string $field): array {
    if (!$contest->hasField($field) || $contest->get($field)->isEmpty()) {
      return [];
    }
    $tids = [];
    foreach ($contest->get($field)->getValue() as $item) {
      $tid = (int) ($item['target_id'] ?? 0);
      if ($tid > 0) {
        $tids[$tid] = $tid;
      }
    }
    if ($tids === []) {
      return [];
    }
    $storage = $this->entityTypeManager->getStorage('taxonomy_term');
    $terms = [];
    foreach ($storage->loadMultiple($tids) as $term) {
      if ($term instanceof \Drupal\taxonomy\TermInterface) {
        $terms[(int) $term->id()] = $term;
        $this->termNames[(int) $term->id()] = (string) $term->label();
      }
    }
    // Сохраняем порядок поля.
    $ordered = [];
    foreach ($tids as $tid) {
      if (isset($terms[$tid])) {
        $ordered[$tid] = $terms[$tid];
      }
    }
    return $ordered;
  }

  /**
   * Название термина по tid.
   */
  public function termName(int $tid): string {
    if ($tid <= 0) {
      return '';
    }
    if (isset($this->termNames[$tid])) {
      return $this->termNames[$tid];
    }
    $term = $this->entityTypeManager->getStorage('taxonomy_term')->load($tid);
    $this->termNames[$tid] = $term instanceof \Drupal\taxonomy\TermInterface ? (string) $term->label() : '';
    return $this->termNames[$tid];
  }

  /**
   * Пользователи из field_jury конкурса.
   *
   * @return int[]
   *   ID пользователей.
   */
  public function juryUserIds(NodeInterface $contest): array {
    if (!$contest->hasField('field_jury') || $contest->get('field_jury')->isEmpty()) {
      return [];
    }
    $ids = [];
    foreach ($contest->get('field_jury')->getValue() as $item) {
      $uid = (int) ($item['target_id'] ?? 0);
      if ($uid > 0) {
        $ids[$uid] = $uid;
      }
    }
    return array_values($ids);
  }

  /**
   * Доступ к кабинету жюри: назначенное жюри или администратор.
   */
  public function isJuryMember(NodeInterface $contest, AccountInterface $account): bool {
    if ($account->hasPermission('administer contests')) {
      return TRUE;
    }
    if (!$account->hasPermission('jury score')) {
      return FALSE;
    }
    $uid = (int) $account->id();
    return $uid > 0 && in_array($uid, $this->juryUserIds($contest), TRUE);
  }

  /**
   * Критерии оценки конкурса.
   *
   * Берём field_jury_criteria конкурса (строки «Название|макс»), при пустом -
   * default_criteria из настроек, затем жёсткий fallback.
   *
   * @return array<int, array{index: int, title: string, max: int}>
   *   Критерии.
   */
  public function criteria(NodeInterface $contest): array {
    $lines = [];
    if ($contest->hasField('field_jury_criteria') && !$contest->get('field_jury_criteria')->isEmpty()) {
      foreach ($contest->get('field_jury_criteria')->getValue() as $item) {
        $value = trim((string) ($item['value'] ?? ''));
        if ($value !== '') {
          $lines[] = $value;
        }
      }
    }
    $criteria = $this->parseCriteria($lines);
    if ($criteria !== []) {
      return $criteria;
    }

    $settings = $this->settings();
    $defaultLines = preg_split('/\r\n|\r|\n/', (string) $settings['default_criteria']) ?: [];
    $criteria = $this->parseCriteria($defaultLines);
    if ($criteria !== []) {
      return $criteria;
    }
    return $this->parseCriteria(explode("\n", self::FALLBACK_CRITERIA));
  }

  /**
   * Разбирает строки критериев «Название|макс» в нормализованный список.
   *
   * @param string[] $lines
   *   Строки критериев.
   *
   * @return array<int, array{index: int, title: string, max: int}>
   *   Критерии с индексами 0..N.
   */
  public function parseCriteria(array $lines): array {
    $criteria = [];
    $index = 0;
    foreach ($lines as $line) {
      $line = trim((string) $line);
      if ($line === '') {
        continue;
      }
      $parts = explode('|', $line, 2);
      $title = trim($parts[0]);
      if ($title === '') {
        continue;
      }
      $max = 10;
      if (isset($parts[1]) && trim($parts[1]) !== '') {
        $parsed = (int) trim($parts[1]);
        $max = $parsed > 0 ? min(100, $parsed) : 10;
      }
      $criteria[] = ['index' => $index, 'title' => $title, 'max' => $max];
      $index++;
    }
    return $criteria;
  }

  /**
   * Максимально возможная сумма баллов по критериям.
   *
   * @param array<int, array{index: int, title: string, max: int}> $criteria
   *   Критерии.
   */
  public function criteriaMaxTotal(array $criteria): int {
    $total = 0;
    foreach ($criteria as $criterion) {
      $total += (int) $criterion['max'];
    }
    return $total;
  }

  /**
   * Опубликованные работы конкурса (для публичной страницы и жюри).
   *
   * @param \Drupal\node\NodeInterface $contest
   *   Конкурс.
   * @param array{nomination?: int, age?: int} $filters
   *   Фильтры по номинации и возрастной категории (0 - все).
   *
   * @return array<int, \Drupal\node\NodeInterface>
   *   Работы в порядке создания.
   */
  public function publishedEntries(NodeInterface $contest, array $filters = []): array {
    $storage = $this->entityTypeManager->getStorage('node');
    $query = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', self::BUNDLE_ENTRY)
      ->condition('status', 1)
      ->condition('field_contest', (int) $contest->id())
      ->condition('field_entry_status', 'published')
      ->sort('created', 'ASC')
      ->sort('nid', 'ASC');

    $nomination = (int) ($filters['nomination'] ?? 0);
    if ($nomination > 0) {
      $query->condition('field_nomination', $nomination);
    }
    $age = (int) ($filters['age'] ?? 0);
    if ($age > 0) {
      $query->condition('field_age_category', $age);
    }

    $ids = $query->execute();
    if ($ids === []) {
      return [];
    }
    $entries = [];
    foreach ($storage->loadMultiple($ids) as $entry) {
      if ($entry instanceof NodeInterface) {
        $entries[(int) $entry->id()] = $entry;
      }
    }
    // Сохраняем порядок запроса (created ASC, nid ASC).
    $ordered = [];
    foreach ($ids as $id) {
      if (isset($entries[(int) $id])) {
        $ordered[] = $entries[(int) $id];
      }
    }
    return $ordered;
  }

  /**
   * ID опубликованных работ конкурса.
   *
   * @return int[]
   *   ID работ.
   */
  public function publishedEntryIds(NodeInterface $contest): array {
    return array_map(static fn (NodeInterface $entry): int => (int) $entry->id(), $this->publishedEntries($contest));
  }

  /**
   * Заявки для очереди модерации.
   *
   * @param string $status
   *   moderation|published|rejected|disqualified|all.
   *
   * @return array<int, \Drupal\node\NodeInterface>
   *   Заявки.
   */
  public function entriesForQueue(string $status = 'moderation'): array {
    $storage = $this->entityTypeManager->getStorage('node');
    $query = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', self::BUNDLE_ENTRY);
    if ($status !== 'all') {
      if ($status === 'moderation') {
        $group = $query->orConditionGroup()
          ->condition('field_entry_status', 'moderation')
          ->notExists('field_entry_status');
        $query->condition($group);
      }
      else {
        $query->condition('field_entry_status', $status);
      }
    }
    $query->sort('created', $status === 'moderation' ? 'ASC' : 'DESC')->sort('nid', 'ASC');
    $ids = $query->execute();
    if ($ids === []) {
      return [];
    }
    $entries = [];
    foreach ($storage->loadMultiple($ids) as $entry) {
      if ($entry instanceof NodeInterface) {
        $entries[] = $entry;
      }
    }
    return $entries;
  }

  /**
   * Количество заявок по статусам (для фильтров очереди).
   *
   * @return array<string, int>
   *   status => число.
   */
  public function queueCounts(): array {
    $counts = ['all' => 0, 'moderation' => 0, 'published' => 0, 'rejected' => 0, 'disqualified' => 0];
    $storage = $this->entityTypeManager->getStorage('node');
    $all = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', self::BUNDLE_ENTRY)
      ->count()
      ->execute();
    $counts['all'] = (int) $all;
    foreach (['moderation', 'published', 'rejected', 'disqualified'] as $status) {
      $query = $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('type', self::BUNDLE_ENTRY)
        ->count();
      if ($status === 'moderation') {
        $query->condition($query->orConditionGroup()
          ->condition('field_entry_status', 'moderation')
          ->notExists('field_entry_status'));
      }
      else {
        $query->condition('field_entry_status', $status);
      }
      $counts[$status] = (int) $query->execute();
    }
    return $counts;
  }

  /**
   * Заявки пользователя (все статусы) для «Моих заявок».
   *
   * @return array<int, \Drupal\node\NodeInterface>
   *   Заявки, новые сверху.
   */
  public function userEntries(int $uid): array {
    if ($uid <= 0) {
      return [];
    }
    $storage = $this->entityTypeManager->getStorage('node');
    $query = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', self::BUNDLE_ENTRY)
      ->sort('created', 'DESC')
      ->sort('nid', 'DESC');
    $query->condition($query->orConditionGroup()
      ->condition('uid', $uid)
      ->condition('field_user_author', $uid));
    $ids = $query->execute();
    if ($ids === []) {
      return [];
    }
    $entries = [];
    foreach ($storage->loadMultiple($ids) as $entry) {
      if ($entry instanceof NodeInterface) {
        $entries[] = $entry;
      }
    }
    return $entries;
  }

  /**
   * Число заявок пользователя на конкурс (для лимита).
   */
  public function countUserEntries(int $contestId, int $uid): int {
    if ($contestId <= 0 || $uid <= 0) {
      return 0;
    }
    $storage = $this->entityTypeManager->getStorage('node');
    $query = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', self::BUNDLE_ENTRY)
      ->condition('field_contest', $contestId)
      ->count();
    $query->condition($query->orConditionGroup()
      ->condition('uid', $uid)
      ->condition('field_user_author', $uid));
    return (int) $query->execute();
  }

  /**
   * ID автора работы: field_user_author, иначе владелец узла.
   */
  public function entryAuthorId(NodeInterface $entry): int {
    if ($entry->hasField('field_user_author') && !$entry->get('field_user_author')->isEmpty()) {
      $uid = (int) ($entry->get('field_user_author')->target_id ?? 0);
      if ($uid > 0) {
        return $uid;
      }
    }
    return (int) $entry->getOwnerId();
  }

  /**
   * Загруженный пользователь по ID (с кэшем в пределах запроса).
   */
  public function loadUser(int $uid): ?UserInterface {
    if ($uid <= 0) {
      return NULL;
    }
    if (!array_key_exists($uid, $this->users)) {
      $user = $this->entityTypeManager->getStorage('user')->load($uid);
      $this->users[$uid] = $user instanceof UserInterface ? $user : NULL;
    }
    return $this->users[$uid];
  }

  /**
   * Автор работы (пользователь) или NULL.
   */
  public function entryAuthor(NodeInterface $entry): ?UserInterface {
    return $this->loadUser($this->entryAuthorId($entry));
  }

  /**
   * Принадлежит ли работа пользователю (автор или владелец узла).
   */
  public function isEntryOwner(NodeInterface $entry, AccountInterface $account): bool {
    $uid = (int) $account->id();
    if ($uid <= 0) {
      return FALSE;
    }
    return $uid === $this->entryAuthorId($entry) || $uid === (int) $entry->getOwnerId();
  }

  /**
   * Может ли пользователь редактировать/удалять заявку.
   */
  public function canEditEntry(NodeInterface $entry, AccountInterface $account): bool {
    if ($this->isModerator($account)) {
      return TRUE;
    }
    if (!$this->isEntryOwner($entry, $account)) {
      return FALSE;
    }
    return in_array($this->entryStatus($entry), ['draft', 'moderation', 'rejected'], TRUE);
  }

  /**
   * Модератор конкурсов (или администратор).
   */
  public function isModerator(?AccountInterface $account = NULL): bool {
    $account ??= $this->currentUser;
    return $account->hasPermission('moderate contests') || $account->hasPermission('administer contests');
  }

  /**
   * Администратор конкурсов.
   */
  public function isAdmin(?AccountInterface $account = NULL): bool {
    $account ??= $this->currentUser;
    return $account->hasPermission('administer contests');
  }

  /**
   * Число участников конкурса: уникальные авторы опубликованных работ.
   */
  public function countParticipants(NodeInterface $contest): int {
    $authors = [];
    foreach ($this->publishedEntries($contest) as $entry) {
      $uid = $this->entryAuthorId($entry);
      if ($uid > 0) {
        $authors[$uid] = TRUE;
      }
    }
    return count($authors);
  }

  /**
   * Данные конкурса для шапок и карточек.
   *
   * @return array<string, mixed>
   *   Нормализованные данные.
   */
  public function contestData(NodeInterface $contest): array {
    $status = $this->contestStatus($contest);
    $model = $this->contestModel($contest);
    $deadline = $this->dateRange($contest, 'field_deadline');
    $votePeriod = $this->dateRange($contest, 'field_vote_period');
    $resultsDate = $this->dateValue($contest, 'field_results_date');
    return [
      'id' => (int) $contest->id(),
      'title' => (string) $contest->label(),
      'url' => $this->contestUrl($contest),
      'status' => $status,
      'status_label' => $this->contestStatusLabel($status),
      'model' => $model,
      'model_label' => $this->modelLabel($model),
      'blind' => $this->juryBlind($contest),
      'deadline' => $deadline,
      'vote_period' => $votePeriod,
      'results_date' => $resultsDate !== NULL ? $this->formatTimestamp($resultsDate) : '',
      'accepting' => $this->entryAccepting($contest),
      'voting' => $this->votingState($contest),
      'jury_open' => $this->juryOpen($contest),
    ];
  }

  /**
   * Данные работы для карточек, страницы работы, очереди и «Моих заявок».
   *
   * @param \Drupal\node\NodeInterface $entry
   *   Работа.
   * @param array{blind?: bool, excerpt_length?: int} $options
   *   blind - скрыть автора и возраст (слепая оценка); excerpt_length - длина
   *   анонса описания.
   *
   * @return array<string, mixed>
   *   Нормализованные данные.
   */
  public function entryData(NodeInterface $entry, array $options = []): array {
    $blind = (bool) ($options['blind'] ?? FALSE);
    $excerptLength = (int) ($options['excerpt_length'] ?? 160);
    $contest = $this->entryContest($entry);
    $status = $this->entryStatus($entry);
    $author = $this->entryAuthor($entry);
    $authorId = $this->entryAuthorId($entry);

    $nominationId = (int) ($entry->hasField('field_nomination') ? ($entry->get('field_nomination')->target_id ?? 0) : 0);
    $ageId = (int) ($entry->hasField('field_age_category') ? ($entry->get('field_age_category')->target_id ?? 0) : 0);
    $special = $entry->hasField('field_special_nomination') ? trim((string) ($entry->get('field_special_nomination')->value ?? '')) : '';
    $rejectReason = $entry->hasField('field_reject_reason') ? trim((string) ($entry->get('field_reject_reason')->value ?? '')) : '';
    $descriptionRaw = $entry->hasField('field_description') ? (string) ($entry->get('field_description')->value ?? '') : '';
    $descriptionPlain = $this->plainText($descriptionRaw);

    $created = (int) $entry->getCreatedTime();

    return [
      'id' => (int) $entry->id(),
      'title' => (string) $entry->label(),
      'url' => $this->entryUrl($entry),
      'edit_url' => $this->entryEditUrl($entry),
      'contest' => $contest ? $this->contestData($contest) : NULL,
      'author' => ($blind || $author === NULL) ? NULL : [
        'id' => $authorId,
        'name' => (string) $author->getDisplayName(),
        'url' => $this->userUrl($authorId),
      ],
      'nomination' => ['id' => $nominationId, 'name' => $this->termName($nominationId)],
      'age' => ($blind || $ageId <= 0) ? NULL : ['id' => $ageId, 'name' => $this->termName($ageId)],
      'status' => $status,
      'status_label' => $this->entryStatusLabel($status),
      'special' => $special,
      'reject_reason' => $rejectReason,
      'description' => $descriptionRaw,
      'description_plain' => $descriptionPlain,
      'excerpt' => $this->excerpt($descriptionPlain, $excerptLength),
      'file' => $this->entryFileData($entry),
      'link' => $this->entryLinkData($entry),
      'created' => $created,
      'created_label' => $created > 0 ? $this->formatTimestamp($created) : '',
      'updated' => (int) $entry->getChangedTime(),
      'votes' => 0,
      'is_published' => $status === 'published' && $entry->isPublished(),
      'is_image' => FALSE,
    ];
  }

  /**
   * Загружает конкурс по ID (только узел типа contest).
   */
  public function loadContest(int $contestId): ?NodeInterface {
    if ($contestId <= 0) {
      return NULL;
    }
    $node = $this->entityTypeManager->getStorage('node')->load($contestId);
    return ($node instanceof NodeInterface && $this->isContest($node)) ? $node : NULL;
  }

  /**
   * Загружает работу по ID (только узел типа contest_entry).
   */
  public function loadEntry(int $entryId): ?NodeInterface {
    if ($entryId <= 0) {
      return NULL;
    }
    $node = $this->entityTypeManager->getStorage('node')->load($entryId);
    return ($node instanceof NodeInterface && $this->isEntry($node)) ? $node : NULL;
  }

  /**
   * Конкурс работы (узел) или NULL.
   */
  public function entryContest(NodeInterface $entry): ?NodeInterface {
    if (!$entry->hasField('field_contest') || $entry->get('field_contest')->isEmpty()) {
      return NULL;
    }
    $contest = $entry->get('field_contest')->entity;
    if (!$contest instanceof NodeInterface || !$this->isContest($contest)) {
      return NULL;
    }
    return $contest;
  }

  /**
   * Данные файла работы.
   *
   * @return array{id: int, name: string, url: string, size: int, size_label: string, is_image: bool, type_label: string}|null
   *   Данные файла или NULL.
   */
  public function entryFileData(NodeInterface $entry): ?array {
    if (!$entry->hasField('field_file') || $entry->get('field_file')->isEmpty()) {
      return NULL;
    }
    $file = $entry->get('field_file')->entity;
    if (!$file instanceof FileInterface) {
      return NULL;
    }
    $name = (string) $file->getFilename();
    $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $isImage = in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], TRUE);
    $size = (int) $file->getSize();
    $url = '';
    try {
      $url = \Drupal::service('file_url_generator')->generateString($file->getFileUri());
    }
    catch (\Throwable) {
      $url = '';
    }
    $typeLabel = match ($extension) {
      'pdf' => 'PDF',
      'jpg', 'jpeg', 'png', 'webp' => 'Изображение',
      default => mb_strtoupper($extension, 'UTF-8'),
    };
    return [
      'id' => (int) $file->id(),
      'name' => $name,
      'url' => $url,
      'size' => $size,
      'size_label' => $this->formatBytes($size),
      'is_image' => $isImage,
      'type_label' => $typeLabel,
    ];
  }

  /**
   * Данные внешней ссылки работы.
   *
   * @return array{url: string, title: string}|null
   *   Ссылка или NULL.
   */
  public function entryLinkData(NodeInterface $entry): ?array {
    if (!$entry->hasField('field_link') || $entry->get('field_link')->isEmpty()) {
      return NULL;
    }
    $item = $entry->get('field_link')->first();
    $uri = trim((string) ($item->uri ?? ''));
    if ($uri === '') {
      return NULL;
    }
    if (str_starts_with($uri, 'internal:')) {
      $uri = substr($uri, strlen('internal:'));
    }
    $title = trim((string) ($item->title ?? ''));
    return ['url' => $uri, 'title' => $title !== '' ? $title : $uri];
  }

  /**
   * Размер в человекочитаемом виде: «2,4 МБ».
   */
  public function formatBytes(int $bytes): string {
    if ($bytes < 1024) {
      return $bytes . ' Б';
    }
    if ($bytes < 1024 * 1024) {
      return number_format($bytes / 1024, 0, ',', ' ') . ' КБ';
    }
    return number_format($bytes / (1024 * 1024), 1, ',', ' ') . ' МБ';
  }

  /**
   * Текст без HTML.
   */
  public function plainText(string $text): string {
    $plain = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $plain = preg_replace('/\s+/u', ' ', $plain) ?? $plain;
    return trim($plain);
  }

  /**
   * Анонс текста с многоточием.
   */
  public function excerpt(string $text, int $length = 160): string {
    $text = trim($text);
    if ($length <= 0 || mb_strlen($text, 'UTF-8') <= $length) {
      return $text;
    }
    return rtrim(mb_substr($text, 0, max(1, $length - 1), 'UTF-8')) . '…';
  }

  /**
   * Ссылка на конкурс (канонический URL, с учётом ЧПУ и base path).
   *
   * @param array<string, mixed> $query
   *   Query-параметры.
   */
  public function contestUrl(NodeInterface $contest, array $query = [], string $fragment = ''): string {
    $options = [];
    if ($query !== []) {
      $options['query'] = $query;
    }
    if ($fragment !== '') {
      $options['fragment'] = $fragment;
    }
    try {
      return $contest->toUrl('canonical', $options)->toString();
    }
    catch (\Throwable) {
      return '/node/' . (int) $contest->id();
    }
  }

  /**
   * Ссылка на работу.
   *
   * @param array<string, mixed> $options
   *   Опции Url: query, fragment.
   */
  public function entryUrl(NodeInterface $entry, array $options = []): string {
    try {
      return $entry->toUrl('canonical', $options)->toString();
    }
    catch (\Throwable) {
      return '/node/' . (int) $entry->id();
    }
  }

  /**
   * Ссылка на редактирование работы.
   */
  public function entryEditUrl(NodeInterface $entry): string {
    try {
      return $entry->toUrl('edit-form')->toString();
    }
    catch (\Throwable) {
      return '/node/' . (int) $entry->id() . '/edit';
    }
  }

  /**
   * Ссылка на профиль пользователя.
   */
  public function userUrl(int $uid): string {
    if ($uid <= 0) {
      return '';
    }
    try {
      return Url::fromRoute('entity.user.canonical', ['user' => $uid])->toString();
    }
    catch (\Throwable) {
      return '/user/' . $uid;
    }
  }

  /**
   * Ссылка на список конкурсов (/contests).
   */
  public function contestsListUrl(): string {
    try {
      return Url::fromRoute('view.contests.page_1')->toString();
    }
    catch (\Throwable) {
      return '/contests';
    }
  }

  /**
   * Ссылка «Мои заявки».
   */
  public function myUrl(): string {
    try {
      return Url::fromRoute('astro_contest.my')->toString();
    }
    catch (\Throwable) {
      return '/contests/my';
    }
  }

  /**
   * Ссылка на форму подачи заявки.
   */
  public function applyUrl(NodeInterface $contest): string {
    try {
      return Url::fromRoute('node.add', ['node_type' => self::BUNDLE_ENTRY], ['query' => ['contest' => (int) $contest->id()]])->toString();
    }
    catch (\Throwable) {
      return '/node/add/contest_entry?contest=' . (int) $contest->id();
    }
  }

  /**
   * Ссылка на кабинет жюри.
   */
  public function juryCabinetUrl(NodeInterface $contest): string {
    try {
      return Url::fromRoute('astro_contest.jury', ['contest' => (int) $contest->id()])->toString();
    }
    catch (\Throwable) {
      return '/contests/' . (int) $contest->id() . '/jury';
    }
  }

  /**
   * Ссылка на оценку работы жюри.
   */
  public function juryEntryUrl(NodeInterface $contest, NodeInterface $entry): string {
    try {
      return Url::fromRoute('astro_contest.jury_entry', [
        'contest' => (int) $contest->id(),
        'entry' => (int) $entry->id(),
      ])->toString();
    }
    catch (\Throwable) {
      return '/contests/' . (int) $contest->id() . '/jury/' . (int) $entry->id();
    }
  }

  /**
   * Ссылка на вход с возвратом на страницу.
   */
  public function loginUrl(string $destination): string {
    $query = [];
    if ($destination !== '') {
      $query['destination'] = $destination;
    }
    try {
      return Url::fromRoute('user.login', [], ['query' => $query])->toString();
    }
    catch (\Throwable) {
      return '/user/login';
    }
  }

  /**
   * Ссылка «Пожаловаться» на работу, если маршрут и право доступны.
   */
  public function reportUrl(NodeInterface $entry): ?string {
    $account = $this->currentUser;
    if ($account->isAnonymous() || !$account->hasPermission('report contest entries')) {
      return NULL;
    }
    if ($this->entryStatus($entry) !== 'published' || !$entry->isPublished()) {
      return NULL;
    }
    if ($this->isEntryOwner($entry, $account)) {
      return NULL;
    }
    try {
      $url = Url::fromRoute('astro_moderation.report_contest_entry', ['node' => (int) $entry->id()]);
      if (!$url->access($account)) {
        return NULL;
      }
      return $url->toString();
    }
    catch (\Throwable) {
      return NULL;
    }
  }

  /**
   * Отправляет in-site уведомление (категория contest).
   */
  public function notify(int $uid, string $title, string $body = '', string $link = ''): void {
    if ($uid <= 0 || $this->notifications === NULL || !method_exists($this->notifications, 'create')) {
      return;
    }
    $user = $this->loadUser($uid);
    if ($user === NULL || !$user->isActive()) {
      return;
    }
    try {
      $this->notifications->create($uid, 'contest', $title, $body !== '' ? $body : NULL, $link !== '' ? $link : NULL);
    }
    catch (\Throwable $e) {
      $this->logger->warning('Не удалось создать уведомление конкурса для @uid: @message', [
        '@uid' => $uid,
        '@message' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Пишет запись в журнал модерации (если сущность moderation_log доступна).
   */
  public function log(string $action, string $targetType, int $targetId, string $reason = ''): void {
    try {
      if (!$this->entityTypeManager->hasDefinition('moderation_log')) {
        return;
      }
      $storage = $this->entityTypeManager->getStorage('moderation_log');
      $log = $storage->create([
        'uid' => (int) $this->currentUser->id(),
        'action' => $action,
        'target_type' => $targetType,
        'target_id' => $targetId,
        'reason' => $reason,
      ]);
      $log->save();
    }
    catch (\Throwable $e) {
      $this->logger->warning('Не удалось записать действие @action в журнал: @message', [
        '@action' => $action,
        '@message' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Публикует работу: статус published, уведомления автору и жюри, журнал.
   */
  public function publishEntry(NodeInterface $entry): void {
    $contest = $this->entryContest($entry);
    $authorId = $this->entryAuthorId($entry);
    $title = (string) $entry->label();
    $entry->set('field_entry_status', 'published');
    if ($entry->hasField('field_reject_reason')) {
      $entry->set('field_reject_reason', '');
    }
    $entry->setPublished(TRUE);
    $entry->save();

    $this->log(self::LOG_ENTRY_PUBLISHED, 'contest_entry', (int) $entry->id(), 'Работа опубликована');

    $contestTitle = $contest ? (string) $contest->label() : 'конкурс';
    $this->notify(
      $authorId,
      'Работа опубликована',
      'Работа «' . $title . '» опубликована на странице конкурса «' . $contestTitle . '».',
      '/node/' . (int) $entry->id()
    );

    if ($contest) {
      if (in_array($this->contestStatus($contest), ['priem', 'golosovanie'], TRUE)) {
        foreach ($this->juryUserIds($contest) as $jurorId) {
          if ($jurorId === $authorId) {
            continue;
          }
          $this->notify(
            $jurorId,
            'Новая работа для оценки',
            'В конкурсе «' . $contestTitle . '» опубликована работа «' . $title . '».',
            '/contests/' . (int) $contest->id() . '/jury/' . (int) $entry->id()
          );
        }
      }
    }
  }

  /**
   * Отклоняет или дисквалифицирует работу с обязательной причиной.
   *
   * @param string $action
   *   reject|disqualify.
   *
   * @throws \InvalidArgumentException
   *   Если причина пуста или слишком длинная.
   */
  public function rejectEntry(NodeInterface $entry, string $action, string $reason): void {
    $reason = trim($reason);
    if ($reason === '') {
      throw new \InvalidArgumentException('Укажите причину: без неё работу нельзя отклонить или дисквалифицировать.');
    }
    if (mb_strlen($reason, 'UTF-8') > 1000) {
      throw new \InvalidArgumentException('Причина слишком длинная: не больше 1000 знаков.');
    }
    $status = $action === 'disqualify' ? 'disqualified' : 'rejected';
    $contest = $this->entryContest($entry);
    $authorId = $this->entryAuthorId($entry);
    $title = (string) $entry->label();

    $entry->set('field_entry_status', $status);
    if ($entry->hasField('field_reject_reason')) {
      $entry->set('field_reject_reason', $reason);
    }
    $entry->save();

    $this->log(
      $status === 'disqualified' ? self::LOG_ENTRY_DISQUALIFIED : self::LOG_ENTRY_REJECTED,
      'contest_entry',
      (int) $entry->id(),
      $reason
    );

    $contestTitle = $contest ? (string) $contest->label() : 'конкурс';
    $verb = $status === 'disqualified' ? 'дисквалифицирована' : 'отклонена';
    $this->notify(
      $authorId,
      $status === 'disqualified' ? 'Работа дисквалифицирована' : 'Работа отклонена',
      'Работа «' . $title . '» на конкурсе «' . $contestTitle . '» ' . $verb . '. Причина: ' . $reason,
      '/node/' . (int) $entry->id()
    );
  }

  /**
   * Публикует итоги или переводит конкурс в архив.
   *
   * @param string $status
   *   itogi|arkhiv.
   */
  public function setContestStatus(NodeInterface $contest, string $status, string $reason): void {
    if (!in_array($status, ['itogi', 'arkhiv'], TRUE)) {
      throw new \InvalidArgumentException('Недопустимый статус конкурса.');
    }
    $contest->set('field_contest_status', $status);
    $contest->save();
    $this->log(self::LOG_RESULTS_PUBLISHED, 'contest', (int) $contest->id(), $reason);
  }

}
