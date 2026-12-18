<?php

declare(strict_types=1);

namespace Drupal\astro_community\Routing;

use Drupal\Core\Routing\RouteSubscriberBase;
use Symfony\Component\Routing\RouteCollection;

/**
 * Подменяет заголовки стандартных маршрутов комментариев на русские.
 */
final class RouteSubscriber extends RouteSubscriberBase {

  /**
   * {@inheritdoc}
   */
  protected function alterRoutes(RouteCollection $collection): void {
    if ($route = $collection->get('entity.comment.edit_form')) {
      $route->setDefault('_title', 'Редактировать комментарий');
    }
    if ($route = $collection->get('entity.comment.delete_form')) {
      $route->setDefault('_title', 'Удалить комментарий');
    }
    if ($route = $collection->get('comment.reply')) {
      $route->setDefault('_title_callback', '\Drupal\astro_community\Controller\ReplyTitle::title');
    }
  }

}
