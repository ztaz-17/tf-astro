<?php

declare(strict_types=1);

namespace Drupal\astro_points;

use Drupal\astro_points\PointTransactionInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityListBuilder;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Список транзакций баллов для администратора.
 */
final class PointTransactionListBuilder extends EntityListBuilder {

  /**
   * Конструктор списка.
   */
  public function __construct(
    EntityTypeInterface $entity_type,
    EntityStorageInterface $storage,
    private readonly DateFormatterInterface $dateFormatter,
    private readonly ConfigFactoryInterface $configFactory,
  ) {
    parent::__construct($entity_type, $storage);
  }

  /**
   * {@inheritdoc}
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type): static {
    return new static(
      $entity_type,
      $container->get('entity_type.manager')->getStorage($entity_type->id()),
      $container->get('date.formatter'),
      $container->get('config.factory'),
    );
  }

  /**
   * {@inheritdoc}
   *
   * Свежие транзакции сверху. Отдельной entity-проверки доступа не нужно:
   * доступ к списку закрыт правом на маршруте.
   */
  protected function getEntityListQuery(): QueryInterface {
    $query = $this->getStorage()->getQuery()
      ->accessCheck(FALSE)
      ->sort('created', 'DESC')
      ->sort('id', 'DESC');

    if ($this->limit) {
      $query->pager($this->limit);
    }

    return $query;
  }

  /**
   * {@inheritdoc}
   */
  public function render(): array {
    $build = parent::render();
    $build['table']['#empty'] = $this->t('Транзакций пока нет.');

    return $build;
  }

  /**
   * {@inheritdoc}
   */
  public function buildHeader(): array {
    return [
      'id' => $this->t('ID'),
      'created' => $this->t('Дата'),
      'uid' => $this->t('Пользователь'),
      'action' => $this->t('Действие'),
      'points' => $this->t('Баллы'),
      'source' => $this->t('Источник'),
      'revoked' => $this->t('Отозвана'),
      'message' => $this->t('Комментарий'),
      'operations' => $this->t('Операции'),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function buildRow(EntityInterface $entity): array {
    if (!$entity instanceof PointTransactionInterface) {
      return [];
    }

    $user = $entity->get('uid')->entity;
    $userLabel = $user !== NULL
      ? $user->getDisplayName()
      : (string) $this->t('Удалён (ID @id)', ['@id' => $entity->getUserId()]);

    $source = '';
    $sourceType = $entity->getSourceEntityType();
    if ($sourceType !== NULL) {
      $sourceId = $entity->getSourceEntityId();
      $source = $sourceId !== NULL ? sprintf('%s:%d', $sourceType, $sourceId) : $sourceType;
    }

    $message = $entity->getMessage();
    if (mb_strlen($message) > 120) {
      $message = mb_substr($message, 0, 117) . '...';
    }

    $points = $entity->getPoints();

    return [
      'id' => $entity->id(),
      'created' => $this->dateFormatter->format($entity->getCreatedTime(), 'short'),
      'uid' => $userLabel,
      'action' => $this->getActionLabel($entity->getAction()),
      'points' => $points > 0 ? '+' . $points : (string) $points,
      'source' => $source,
      'revoked' => $entity->isRevoked() ? $this->t('Да') : $this->t('Нет'),
      'message' => $message,
      'operations' => [
        'data' => $this->buildOperations($entity),
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function getDefaultOperations(EntityInterface $entity): array {
    $operations = [];

    if ($entity instanceof PointTransactionInterface && !$entity->isRevoked() && $entity->getPoints() > 0) {
      $operations['revoke'] = [
        'title' => $this->t('Отозвать'),
        'weight' => 10,
        'url' => Url::fromRoute('astro_points.transaction.revoke', ['point_transaction' => $entity->id()]),
      ];
    }

    return $operations;
  }

  /**
   * Возвращает человекочитаемое название действия.
   */
  private function getActionLabel(string $action): string {
    if ($action === 'manual') {
      return (string) $this->t('Ручная корректировка');
    }

    $actions = $this->configFactory->get(PointsManager::SETTINGS_NAME)->get('actions');
    if (is_array($actions) && isset($actions[$action]['label'])) {
      return (string) $actions[$action]['label'];
    }

    return $action;
  }

}
