<?php

declare(strict_types=1);

namespace Drupal\astro_points;

use Drupal\astro_points\PointTransactionInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\user\UserInterface;
use Psr\Log\LoggerInterface;

/**
 * Начисляет и списывает баллы, ведёт журнал транзакций и пересчитывает уровни.
 */
final class PointsManager {

  /**
   * Имя конфигурации модуля.
   */
  public const SETTINGS_NAME = 'astro_points.settings';

  /**
   * Конструктор сервиса.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly TimeInterface $time,
    private readonly Connection $database,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Начисляет или списывает баллы пользователю.
   *
   * @param int|string $uid
   *   ID пользователя.
   * @param string $action
   *   Машинное имя действия: register, comment, forum_topic и т.д.
   * @param int|null $points
   *   Баллы. NULL — взять значение из настроек действия. Отрицательное число
   *   создаёт отозванную транзакцию и списывает баллы.
   * @param string|null $source_entity_type
   *   Тип объекта-источника (node, comment, ...).
   * @param int|string|null $source_entity_id
   *   ID объекта-источника.
   * @param string $message
   *   Комментарий администратора (для ручных корректировок и отзывов).
   *
   * @return \Drupal\astro_points\PointTransactionInterface|null
   *   Созданная транзакция или NULL, если начисление не выполнено: действие
   *   не настроено на ненулевые баллы либо исчерпан суточный лимит.
   *
   * @throws \InvalidArgumentException
   *   Если пользователь, действие или количество баллов некорректны.
   * @throws \RuntimeException
   *   Если поля пользователя не установлены.
   */
  public function award(
    int|string $uid,
    string $action,
    ?int $points = NULL,
    ?string $source_entity_type = NULL,
    int|string|null $source_entity_id = NULL,
    string $message = '',
  ): ?PointTransactionInterface {
    $uid = (int) $uid;
    if ($uid <= 0) {
      throw new \InvalidArgumentException('Для начисления баллов нужен существующий пользователь.');
    }

    $action = trim($action);
    if ($action === '') {
      throw new \InvalidArgumentException('Не указано машинное имя действия.');
    }

    $actionConfig = $this->getActions()[$action] ?? NULL;
    if ($actionConfig === NULL && $points === NULL) {
      throw new \InvalidArgumentException(sprintf('Неизвестное действие "%s": не заданы баллы в настройках и не передан параметр $points.', $action));
    }

    $pointsToAward = $points ?? (int) ($actionConfig['points'] ?? 0);
    $limit = (int) ($actionConfig['limit'] ?? 0);

    // Ноль баллов не создаёт транзакцию: действие отключено настройками.
    if ($pointsToAward === 0) {
      return NULL;
    }

    // Суточный лимит действует только для начислений (положительных баллов).
    if ($pointsToAward > 0 && $limit > 0 && $this->getDailyCount($uid, $action) >= $limit) {
      return NULL;
    }

    $userStorage = $this->entityTypeManager->getStorage('user');
    $user = $userStorage->load($uid);
    if (!$user instanceof UserInterface) {
      throw new \InvalidArgumentException(sprintf('Пользователь %d не найден.', $uid));
    }
    if (!$user->hasField('field_points') || !$user->hasField('field_level')) {
      throw new \RuntimeException('У сущности user нет полей field_points/field_level: модуль установлен не полностью.');
    }

    $sourceType = $source_entity_type !== NULL ? trim($source_entity_type) : '';
    $sourceId = $source_entity_id !== NULL && (int) $source_entity_id > 0 ? (int) $source_entity_id : NULL;

    $databaseTransaction = $this->database->startTransaction();
    try {
      $transactionStorage = $this->entityTypeManager->getStorage('point_transaction');
      /** @var \Drupal\astro_points\PointTransactionInterface $transaction */
      $transaction = $transactionStorage->create([
        'uid' => $uid,
        'action' => $action,
        'points' => $pointsToAward,
        'source_entity_type' => $sourceType !== '' ? $sourceType : NULL,
        'source_entity_id' => $sourceId,
        // Отрицательное начисление — это списание, оно сразу помечается
        // отозванной транзакцией и не учитывается в суточных лимитах.
        'revoked' => $pointsToAward < 0,
        'message' => $message,
        'created' => $this->time->getCurrentTime(),
      ]);
      $transaction->save();

      $currentPoints = (int) ($user->get('field_points')->value ?? 0);
      $newPoints = $currentPoints + $pointsToAward;
      $user->set('field_points', $newPoints);
      // Уровень пересчитываем сразу, чтобы не сохранять пользователя дважды.
      $user->set('field_level', $this->calculateLevel($newPoints));
      $user->save();
    }
    catch (\Throwable $e) {
      $databaseTransaction->rollBack();
      $this->logger->error(sprintf('Не удалось начислить баллы пользователю %d (%s): %s', $uid, $action, $e->getMessage()));
      throw $e;
    }

    return $transaction;
  }

  /**
   * Отзывает транзакцию и списывает начисленные по ней баллы.
   *
   * @param int|string $transaction_id
   *   ID транзакции.
   * @param string $message
   *   Причина отзыва, попадёт в поле message транзакции.
   *
   * @return \Drupal\astro_points\PointTransactionInterface
   *   Отозванная транзакция.
   *
   * @throws \InvalidArgumentException
   *   Если транзакция не найдена, уже отозвана или не является начислением.
   */
  public function revoke(int|string $transaction_id, string $message = ''): PointTransactionInterface {
    $transaction_id = (int) $transaction_id;
    $transactionStorage = $this->entityTypeManager->getStorage('point_transaction');
    $transaction = $transactionStorage->load($transaction_id);
    if (!$transaction instanceof PointTransactionInterface) {
      throw new \InvalidArgumentException(sprintf('Транзакция %d не найдена.', $transaction_id));
    }
    if ($transaction->isRevoked()) {
      throw new \InvalidArgumentException(sprintf('Транзакция %d уже отозвана.', $transaction_id));
    }
    if ($transaction->getPoints() <= 0) {
      throw new \InvalidArgumentException('Отозвать можно только транзакцию с положительными баллами.');
    }

    $uid = $transaction->getUserId();
    $message = trim($message);

    $databaseTransaction = $this->database->startTransaction();
    try {
      $transaction->set('revoked', TRUE);
      if ($message !== '') {
        // Сохраняем исходный комментарий и добавляем причину отзыва.
        $existingMessage = $transaction->getMessage();
        $transaction->set('message', $existingMessage !== '' ? $existingMessage . "\n" . $message : $message);
      }
      $transaction->save();

      $user = $this->entityTypeManager->getStorage('user')->load($uid);
      if ($user instanceof UserInterface && $user->hasField('field_points') && $user->hasField('field_level')) {
        $newPoints = (int) ($user->get('field_points')->value ?? 0) - $transaction->getPoints();
        $user->set('field_points', $newPoints);
        $user->set('field_level', $this->calculateLevel($newPoints));
        $user->save();
      }
      else {
        // Пользователь удалён или поля отсутствуют: журнал всё равно закрываем.
        $this->logger->warning(sprintf('Транзакция %d отозвана, но пользователь %d не найден — баллы не списаны.', $transaction_id, $uid));
      }
    }
    catch (\Throwable $e) {
      $databaseTransaction->rollBack();
      $this->logger->error(sprintf('Не удалось отозвать транзакцию %d: %s', $transaction_id, $e->getMessage()));
      throw $e;
    }

    return $transaction;
  }

  /**
   * Считает количество начислений действия за текущие сутки сайта.
   *
   * Учитываются только неотозванные транзакции; списания не считаются.
   *
   * @param int|string $uid
   *   ID пользователя.
   * @param string $action
   *   Машинное имя действия.
   *
   * @return int
   *   Количество начислений за сегодня.
   */
  public function getDailyCount(int|string $uid, string $action): int {
    $storage = $this->entityTypeManager->getStorage('point_transaction');
    $count = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('uid', (int) $uid)
      ->condition('action', $action)
      ->condition('revoked', 0)
      ->condition('created', $this->getDayStart(), '>=')
      ->count()
      ->execute();

    return (int) $count;
  }

  /**
   * Пересчитывает уровень пользователя по сумме баллов.
   *
   * @param int|string $uid
   *   ID пользователя.
   *
   * @return int
   *   Номер уровня (1 — первый уровень из настроек).
   *
   * @throws \InvalidArgumentException
   *   Если пользователь не найден.
   * @throws \RuntimeException
   *   Если поля пользователя не установлены.
   */
  public function recalculateLevel(int|string $uid): int {
    $user = $this->entityTypeManager->getStorage('user')->load((int) $uid);
    if (!$user instanceof UserInterface) {
      throw new \InvalidArgumentException(sprintf('Пользователь %d не найден.', (int) $uid));
    }
    if (!$user->hasField('field_points') || !$user->hasField('field_level')) {
      throw new \RuntimeException('У сущности user нет полей field_points/field_level: модуль установлен не полностью.');
    }

    $level = $this->calculateLevel((int) ($user->get('field_points')->value ?? 0));
    if ((int) ($user->get('field_level')->value ?? 0) !== $level) {
      $user->set('field_level', $level);
      $user->save();
    }

    return $level;
  }

  /**
   * Вычисляет номер уровня по сумме баллов.
   *
   * @param int $points
   *   Сумма баллов.
   *
   * @return int
   *   Номер уровня, начиная с 1.
   */
  public function calculateLevel(int $points): int {
    $level = 1;
    foreach ($this->getLevels() as $index => $levelInfo) {
      if ($points >= $levelInfo['threshold']) {
        $level = $index + 1;
      }
      else {
        break;
      }
    }

    return $level;
  }

  /**
   * Возвращает уровни из настроек, отсортированные по порогу.
   *
   * @return array<int, array{threshold: int, name: string}>
   *   Список уровней.
   */
  public function getLevels(): array {
    $levels = $this->configFactory->get(self::SETTINGS_NAME)->get('levels');
    if (!is_array($levels)) {
      return [];
    }

    $normalized = [];
    foreach ($levels as $level) {
      if (!is_array($level)) {
        continue;
      }
      $normalized[] = [
        'threshold' => (int) ($level['threshold'] ?? 0),
        'name' => (string) ($level['name'] ?? ''),
      ];
    }
    usort($normalized, static fn (array $a, array $b): int => $a['threshold'] <=> $b['threshold']);

    return $normalized;
  }

  /**
   * Возвращает описание уровня по его номеру.
   *
   * @param int $level
   *   Номер уровня (1 — первый).
   *
   * @return array{level: int, threshold: int, name: string}
   *   Номер, порог и название уровня. Если уровней нет в настройках,
   *   возвращается пустое название с порогом 0.
   */
  public function getLevelInfo(int $level): array {
    $levels = $this->getLevels();
    if ($levels === []) {
      return ['level' => 1, 'threshold' => 0, 'name' => ''];
    }

    $index = max(0, min($level - 1, count($levels) - 1));

    return ['level' => $index + 1] + $levels[$index];
  }

  /**
   * Возвращает название уровня по его номеру.
   */
  public function getLevelName(int $level): string {
    return $this->getLevelInfo($level)['name'];
  }

  /**
   * Возвращает действия из настроек.
   *
   * @return array<string, array{label: string, points: int, limit: int}>
   *   Настройки действий, проиндексированные машинным именем.
   */
  public function getActions(): array {
    $actions = $this->configFactory->get(self::SETTINGS_NAME)->get('actions');
    if (!is_array($actions)) {
      return [];
    }

    $normalized = [];
    foreach ($actions as $name => $action) {
      if (!is_array($action)) {
        continue;
      }
      $normalized[(string) $name] = [
        'label' => (string) ($action['label'] ?? $name),
        'points' => (int) ($action['points'] ?? 0),
        'limit' => (int) ($action['limit'] ?? 0),
      ];
    }

    return $normalized;
  }

  /**
   * Возвращает начало текущих суток в часовом поясе сайта.
   */
  private function getDayStart(): int {
    $timezoneName = (string) $this->configFactory->get('system.date')->get('timezone.default');
    if ($timezoneName === '') {
      $timezoneName = date_default_timezone_get();
    }
    try {
      $timezone = new \DateTimeZone($timezoneName);
    }
    catch (\Exception) {
      $timezone = new \DateTimeZone(date_default_timezone_get());
    }

    $now = (new \DateTimeImmutable('@' . $this->time->getCurrentTime()))->setTimezone($timezone);

    return $now->setTime(0, 0)->getTimestamp();
  }

}
