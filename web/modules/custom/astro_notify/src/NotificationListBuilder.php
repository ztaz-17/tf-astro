<?php

declare(strict_types=1);

namespace Drupal\astro_notify;

use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityListBuilder;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Административный список уведомлений всех пользователей.
 */
final class NotificationListBuilder extends EntityListBuilder {

  /**
   * Конструктор списка.
   */
  public function __construct(
    EntityTypeInterface $entity_type,
    EntityStorageInterface $storage,
    private readonly DateFormatterInterface $dateFormatter,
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
    );
  }

  /**
   * {@inheritdoc}
   *
   * Свежие уведомления сверху. Доступ к списку закрыт правом на маршруте,
   * поэтому фильтр по владельцу не нужен.
   */
  protected function getEntityListQuery(): QueryInterface {
    return $this->getStorage()->getQuery()
      ->accessCheck(FALSE)
      ->sort('created', 'DESC')
      ->sort('id', 'DESC');
  }

  /**
   * {@inheritdoc}
   */
  public function render(): array {
    $build = parent::render();
    $build['table']['#empty'] = $this->t('Уведомлений пока нет.');

    return $build;
  }

  /**
   * {@inheritdoc}
   */
  public function buildHeader(): array {
    return [
      'id' => $this->t('ID'),
      'uid' => $this->t('Получатель'),
      'category' => $this->t('Категория'),
      'title' => $this->t('Заголовок'),
      'link' => $this->t('Ссылка'),
      'status' => $this->t('Статус'),
      'created' => $this->t('Дата'),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function buildRow(EntityInterface $entity): array {
    if (!$entity instanceof NotificationInterface) {
      return [];
    }

    $owner = $entity->getOwner();
    $ownerLabel = $owner instanceof UserInterface
      ? $owner->getDisplayName()
      : $this->t('Удалён (ID @id)', ['@id' => $entity->getOwnerId()]);

    return [
      'id' => $entity->id(),
      'uid' => $ownerLabel,
      'category' => $entity->getCategoryLabel(),
      'title' => $entity->getTitleText(),
      'link' => $entity->getLinkPath(),
      'status' => $entity->isUnread() ? $this->t('Непрочитано') : $this->t('Прочитано'),
      'created' => $this->dateFormatter->format($entity->getCreatedTime(), 'astro_date_datetime'),
    ];
  }

}
