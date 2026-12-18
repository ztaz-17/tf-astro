<?php

declare(strict_types=1);

namespace Drupal\astro_contest\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Url;
use Drupal\astro_contest\Entity\ContestVote;
use Drupal\node\NodeInterface;

/**
 * Голосование на конкурсах: контекст, голоса, смена и аннулирование.
 *
 * Правила: один голос на пользователя в номинации; смена разрешена только
 * при field_vote_change конкурса; ограничение возраста аккаунта; защита от
 * частых смен через flood; голосовать можно только за published-работу в
 * активном периоде голосования.
 */
final class ContestVoteManager {

  public const FLOOD_NAME = 'astro_contest_vote_change';

  /**
   * Конструктор сервиса.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly Connection $database,
    private readonly TimeInterface $time,
    private readonly AccountProxyInterface $currentUser,
    private readonly FloodInterface $flood,
    private readonly LoggerChannelInterface $logger,
    private readonly ContestManager $manager,
  ) {}

  /**
   * Можно ли голосовать этому пользователю и почему.
   *
   * @return array<string, mixed>
   *   Флаги allowed, code, message, login_url, state и данные аккаунта.
   */
  public function votingContext(NodeInterface $contest, ?AccountInterface $account = NULL): array {
    $account ??= $this->currentUser;
    $state = $this->manager->votingState($contest);
    $settings = $this->manager->settings();
    $context = [
      'allowed' => FALSE,
      'code' => '',
      'message' => '',
      'login_url' => '',
      'state' => $state,
      'model_zhuri' => !$state['allows_voting'],
      'authenticated' => $account->isAuthenticated(),
      'has_permission' => $account->hasPermission('vote in contests'),
      'too_young' => FALSE,
      'min_hours' => (int) $settings['vote_min_account_age_hours'],
    ];

    if (!$state['allows_voting']) {
      $context['code'] = 'model_zhuri';
      $context['message'] = $state['message'];
      return $context;
    }
    if (!$state['active']) {
      $context['code'] = $state['code'];
      $context['message'] = $state['message'];
      return $context;
    }
    if (!$account->isAuthenticated()) {
      $context['code'] = 'guest';
      $context['message'] = 'Войдите, чтобы голосовать: голос привязывается к аккаунту.';
      $context['login_url'] = $this->manager->loginUrl($this->manager->contestUrl($contest));
      return $context;
    }
    if (!$account->hasPermission('vote in contests')) {
      $context['code'] = 'no_permission';
      $context['message'] = 'У вашего аккаунта нет права голосовать на конкурсах.';
      return $context;
    }

    $minHours = (int) $settings['vote_min_account_age_hours'];
    if ($minHours > 0) {
      $user = $this->manager->loadUser((int) $account->id());
      $created = $user ? (int) $user->getCreatedTime() : 0;
      if ($created > 0 && ($this->time->getRequestTime() - $created) < $minHours * 3600) {
        $context['too_young'] = TRUE;
        $context['code'] = 'too_young';
        $context['message'] = sprintf(
          'Голосовать можно пользователям, чей аккаунт создан не менее %d ч. назад. Ваш аккаунт создан недавно - попробуйте позже.',
          $minHours
        );
        return $context;
      }
    }

    $context['allowed'] = TRUE;
    $context['code'] = 'allowed';
    $context['message'] = '';
    return $context;
  }

  /**
   * Голоса пользователя на конкурсе: nomination_id => голос.
   *
   * @return array<int, \Drupal\astro_contest\Entity\ContestVote>
   *   Голоса по номинациям.
   */
  public function userVotes(NodeInterface $contest, int $uid): array {
    if ($uid <= 0) {
      return [];
    }
    $storage = $this->entityTypeManager->getStorage('contest_vote');
    try {
      $ids = $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('uid', $uid)
        ->condition('contest', (int) $contest->id())
        ->sort('updated', 'DESC')
        ->execute();
    }
    catch (\Throwable $e) {
      return [];
    }
    if ($ids === []) {
      return [];
    }
    $votes = [];
    foreach ($storage->loadMultiple($ids) as $vote) {
      if ($vote instanceof ContestVote) {
        $nominationId = $vote->getNominationId();
        if (!isset($votes[$nominationId])) {
          $votes[$nominationId] = $vote;
        }
      }
    }
    return $votes;
  }

  /**
   * Голос пользователя в номинации или NULL.
   */
  public function userVoteInNomination(NodeInterface $contest, int $uid, int $nominationId): ?ContestVote {
    $votes = $this->userVotes($contest, $uid);
    return $votes[$nominationId] ?? NULL;
  }

  /**
   * Голос пользователя за конкретную работу (если есть).
   */
  public function userVoteForEntry(int $uid, int $entryId): ?ContestVote {
    if ($uid <= 0 || $entryId <= 0) {
      return NULL;
    }
    $storage = $this->entityTypeManager->getStorage('contest_vote');
    try {
      $ids = $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('uid', $uid)
        ->condition('entry', $entryId)
        ->range(0, 1)
        ->execute();
    }
    catch (\Throwable $e) {
      return NULL;
    }
    if ($ids === []) {
      return NULL;
    }
    $vote = $storage->load(reset($ids));
    return $vote instanceof ContestVote ? $vote : NULL;
  }

  /**
   * Все голоса конкурса.
   *
   * @return array<int, \Drupal\astro_contest\Entity\ContestVote>
   *   Голоса.
   */
  public function loadContestVotes(int $contestId): array {
    $storage = $this->entityTypeManager->getStorage('contest_vote');
    try {
      $ids = $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('contest', $contestId)
        ->execute();
    }
    catch (\Throwable $e) {
      $this->logger->warning('Конкурс @cid: не удалось загрузить голоса: @message', [
        '@cid' => $contestId,
        '@message' => $e->getMessage(),
      ]);
      return [];
    }
    if ($ids === []) {
      return [];
    }
    $votes = [];
    foreach ($storage->loadMultiple($ids) as $vote) {
      if ($vote instanceof ContestVote) {
        $votes[] = $vote;
      }
    }
    return $votes;
  }

  /**
   * Голоса за опубликованные работы: всего и по работам.
   *
   * @return array{total: int, by_entry: array<int, int>}
   *   Счётчики по опубликованным работам конкурса.
   */
  public function publishedVoteCounts(NodeInterface $contest): array {
    $entryIds = array_flip($this->manager->publishedEntryIds($contest));
    $byEntry = [];
    $total = 0;
    foreach ($this->loadContestVotes((int) $contest->id()) as $vote) {
      $entryId = $vote->getEntryId();
      if (isset($entryIds[$entryId])) {
        $byEntry[$entryId] = ($byEntry[$entryId] ?? 0) + 1;
        $total++;
      }
    }
    return ['total' => $total, 'by_entry' => $byEntry];
  }

  /**
   * Число голосов за работу.
   */
  public function entryVoteCount(NodeInterface $entry): int {
    $storage = $this->entityTypeManager->getStorage('contest_vote');
    try {
      return (int) $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('entry', (int) $entry->id())
        ->count()
        ->execute();
    }
    catch (\Throwable $e) {
      return 0;
    }
  }

  /**
   * Отдаёт голос или меняет его.
   *
   * @return array{replaced: bool, already: bool, entry_id: int, nomination_id: int}
   *   Результат: заменён ли прежний голос, был ли это тот же выбор.
   *
   * @throws \RuntimeException
   *   Если голосовать нельзя (период, право, возраст, повтор, лимит смен).
   */
  public function castVote(NodeInterface $contest, int $nominationId, int $entryId, ?AccountInterface $account = NULL): array {
    $account ??= $this->currentUser;
    $context = $this->votingContext($contest, $account);
    if (!$context['allowed']) {
      throw new \RuntimeException($context['message']);
    }

    $nominations = $this->manager->contestNominations($contest);
    if (!isset($nominations[$nominationId])) {
      throw new \RuntimeException('Номинация не относится к этому конкурсу.');
    }

    $entry = $this->entityTypeManager->getStorage('node')->load($entryId);
    if (!$entry instanceof NodeInterface || $entry->bundle() !== ContestManager::BUNDLE_ENTRY) {
      throw new \RuntimeException('Работа не найдена.');
    }
    if ((int) ($entry->get('field_contest')->target_id ?? 0) !== (int) $contest->id()) {
      throw new \RuntimeException('Эта работа относится к другому конкурсу.');
    }
    if ($this->manager->entryStatus($entry) !== 'published' || !$entry->isPublished()) {
      throw new \RuntimeException('Голосовать можно только за опубликованную работу.');
    }
    if ((int) ($entry->get('field_nomination')->target_id ?? 0) !== $nominationId) {
      throw new \RuntimeException('Работа относится к другой номинации.');
    }

    $uid = (int) $account->id();
    $settings = $this->manager->settings();
    $allowChange = $contest->hasField('field_vote_change') && (bool) $contest->get('field_vote_change')->value;
    $limit = (int) $settings['vote_change_limit'];
    $window = (int) $settings['vote_change_window'];
    $floodIdentifier = $uid . ':' . (int) $contest->id();
    $now = $this->time->getRequestTime();

    /** @var \Drupal\Core\Entity\EntityStorageInterface $storage */
    $storage = $this->entityTypeManager->getStorage('contest_vote');
    $transaction = $this->database->startTransaction();
    try {
      // Перепроверяем внутри транзакции: пока форма валидировалась, голос мог
      // уйти из другой вкладки.
      $existing = $this->loadExistingVote($uid, (int) $contest->id(), $nominationId);
      if ($existing !== NULL) {
        if ($existing->getEntryId() === $entryId) {
          return ['replaced' => FALSE, 'already' => TRUE, 'entry_id' => $entryId, 'nomination_id' => $nominationId];
        }
        if (!$allowChange) {
          throw new \RuntimeException('Вы уже голосовали в этой номинации. Голос можно отдать только один раз.');
        }
        if ($limit > 0 && !$this->flood->isAllowed(self::FLOOD_NAME, $limit, $window, $floodIdentifier)) {
          $this->logger->warning('Конкурс @cid: пользователь @uid превысил лимит смены голоса (@limit за @window с).', [
            '@cid' => $contest->id(),
            '@uid' => $uid,
            '@limit' => $limit,
            '@window' => $window,
          ]);
          throw new \RuntimeException('Слишком частые смены голоса. Попробуйте изменить голос позже.');
        }
        $existing->set('entry', ['target_id' => $entryId]);
        $existing->set('updated', $now);
        $existing->save();
        if ($limit > 0) {
          $this->flood->register(self::FLOOD_NAME, $window, $floodIdentifier);
        }
        return ['replaced' => TRUE, 'already' => FALSE, 'entry_id' => $entryId, 'nomination_id' => $nominationId];
      }

      $storage->create([
        'contest' => ['target_id' => (int) $contest->id()],
        'nomination' => ['target_id' => $nominationId],
        'entry' => ['target_id' => $entryId],
        'uid' => ['target_id' => $uid],
        'created' => $now,
        'updated' => $now,
      ])->save();
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }

    return ['replaced' => FALSE, 'already' => FALSE, 'entry_id' => $entryId, 'nomination_id' => $nominationId];
  }

  /**
   * Ищет существующий голос пользователя в номинации.
   */
  private function loadExistingVote(int $uid, int $contestId, int $nominationId): ?ContestVote {
    $storage = $this->entityTypeManager->getStorage('contest_vote');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('uid', $uid)
      ->condition('contest', $contestId)
      ->condition('nomination', $nominationId)
      ->sort('updated', 'DESC')
      ->range(0, 1)
      ->execute();
    if ($ids === []) {
      return NULL;
    }
    $vote = $storage->load(reset($ids));
    return $vote instanceof ContestVote ? $vote : NULL;
  }

  /**
   * Меняет голос по решению модератора.
   *
   * @return array{old_entry_id: int, new_entry_id: int}
   *   Прежняя и новая работы.
   *
   * @throws \RuntimeException
   *   Если новая работа недопустима.
   */
  public function adminChangeVote(ContestVote $vote, int $newEntryId, ?AccountInterface $moderator = NULL): array {
    $moderator ??= $this->currentUser;
    $oldEntryId = $vote->getEntryId();
    if ($oldEntryId === $newEntryId) {
      throw new \RuntimeException('Эта работа уже выбрана в голосе.');
    }
    $entry = $this->entityTypeManager->getStorage('node')->load($newEntryId);
    if (!$entry instanceof NodeInterface || $entry->bundle() !== ContestManager::BUNDLE_ENTRY) {
      throw new \RuntimeException('Работа не найдена.');
    }
    if ((int) ($entry->get('field_contest')->target_id ?? 0) !== $vote->getContestId()) {
      throw new \RuntimeException('Работа относится к другому конкурсу.');
    }
    if ((int) ($entry->get('field_nomination')->target_id ?? 0) !== $vote->getNominationId()) {
      throw new \RuntimeException('Работа относится к другой номинации.');
    }
    if ($this->manager->entryStatus($entry) !== 'published' || !$entry->isPublished()) {
      throw new \RuntimeException('Голос можно перенести только на опубликованную работу.');
    }

    $vote->set('entry', ['target_id' => $newEntryId]);
    $vote->set('updated', $this->time->getRequestTime());
    $vote->save();

    $oldEntry = $this->entityTypeManager->getStorage('node')->load($oldEntryId);
    $oldTitle = $oldEntry instanceof NodeInterface ? (string) $oldEntry->label() : ('#' . $oldEntryId);
    $voter = $this->manager->loadUser($vote->getUserId());
    $voterName = $voter ? (string) $voter->getDisplayName() : ('Пользователь #' . $vote->getUserId());
    $nomination = $this->manager->termName($vote->getNominationId());
    $reason = sprintf(
      'Голос пользователя «%s» в номинации «%s» изменён: «%s» → «%s».',
      $voterName,
      $nomination,
      $oldTitle,
      (string) $entry->label()
    );
    $this->manager->log(ContestManager::LOG_VOTE_CHANGED, 'contest_entry', $newEntryId, $reason);

    $this->manager->notify(
      $vote->getUserId(),
      'Ваш голос изменён модератором',
      'В номинации «' . $nomination . '» ваш голос перенесён на работу «' . (string) $entry->label() . '».',
      '/node/' . $newEntryId
    );

    return ['old_entry_id' => $oldEntryId, 'new_entry_id' => $newEntryId];
  }

  /**
   * Аннулирует голос по решению модератора.
   *
   * @return array{entry_id: int, uid: int, nomination_id: int}
   *   Данные удалённого голоса.
   *
   * @throws \RuntimeException
   *   Если голос не найден.
   */
  public function adminAnnulVote(ContestVote $vote, ?AccountInterface $moderator = NULL): array {
    $moderator ??= $this->currentUser;
    $entryId = $vote->getEntryId();
    $uid = $vote->getUserId();
    $nominationId = $vote->getNominationId();
    $contestId = $vote->getContestId();

    $entry = $this->entityTypeManager->getStorage('node')->load($entryId);
    $entryTitle = $entry instanceof NodeInterface ? (string) $entry->label() : ('#' . $entryId);
    $voter = $this->manager->loadUser($uid);
    $voterName = $voter ? (string) $voter->getDisplayName() : ('Пользователь #' . $uid);
    $nomination = $this->manager->termName($nominationId);

    $vote->delete();

    $reason = sprintf(
      'Голос пользователя «%s» в номинации «%s» за работу «%s» аннулирован.',
      $voterName,
      $nomination,
      $entryTitle
    );
    $this->manager->log(ContestManager::LOG_VOTE_ANNULLED, 'contest_entry', $entryId, $reason);

    $this->manager->notify(
      $uid,
      'Ваш голос аннулирован',
      'Голос в номинации «' . $nomination . '» за работу «' . $entryTitle . '» аннулирован модератором.',
      '/contests/' . $contestId
    );

    return ['entry_id' => $entryId, 'uid' => $uid, 'nomination_id' => $nominationId];
  }

  /**
   * Голоса для админ-страницы (с фильтром по конкурсу).
   *
   * @return array<int, \Drupal\astro_contest\Entity\ContestVote>
   *   Голоса, свежие сверху.
   */
  public function votesForAdmin(?int $contestId = NULL, int $limit = 200): array {
    $storage = $this->entityTypeManager->getStorage('contest_vote');
    $query = $storage->getQuery()
      ->accessCheck(FALSE)
      ->sort('updated', 'DESC')
      ->sort('id', 'DESC');
    if ($contestId !== NULL && $contestId > 0) {
      $query->condition('contest', $contestId);
    }
    if ($limit > 0) {
      $query->range(0, $limit);
    }
    try {
      $ids = $query->execute();
    }
    catch (\Throwable $e) {
      return [];
    }
    if ($ids === []) {
      return [];
    }
    $votes = [];
    foreach ($storage->loadMultiple($ids) as $vote) {
      if ($vote instanceof ContestVote) {
        $votes[] = $vote;
      }
    }
    return $votes;
  }

  /**
   * Ссылка на изменение голоса.
   */
  public function voteChangeUrl(ContestVote $vote): string {
    try {
      return Url::fromRoute('astro_contest.vote_change', ['contest_vote' => (int) $vote->id()])->toString();
    }
    catch (\Throwable) {
      return '/admin/community/contest-votes/' . (int) $vote->id() . '/change';
    }
  }

  /**
   * Ссылка на аннулирование голоса.
   */
  public function voteAnnulUrl(ContestVote $vote): string {
    try {
      return Url::fromRoute('astro_contest.vote_annul', ['contest_vote' => (int) $vote->id()])->toString();
    }
    catch (\Throwable) {
      return '/admin/community/contest-votes/' . (int) $vote->id() . '/annul';
    }
  }

}
