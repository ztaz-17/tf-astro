<?php

declare(strict_types=1);

namespace Drupal\astro_notify;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Доступ к уведомлению: владелец или администратор уведомлений.
 */
final class NotificationAccessControlHandler extends EntityAccessControlHandler {

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {
    $adminPermission = $this->entityType->getAdminPermission();
    if ($adminPermission !== NULL && $account->hasPermission($adminPermission)) {
      return AccessResult::allowed()->cachePerPermissions();
    }

    if (!$entity instanceof NotificationInterface) {
      return AccessResult::neutral();
    }

    $isOwner = $account->isAuthenticated()
      && (int) $entity->getOwnerId() === (int) $account->id();

    if (in_array($operation, ['view', 'update', 'delete'], TRUE)) {
      return AccessResult::allowedIf($isOwner)
        ->cachePerUser()
        ->addCacheableDependency($entity);
    }

    return AccessResult::neutral()
      ->cachePerUser()
      ->addCacheableDependency($entity);
  }

}
