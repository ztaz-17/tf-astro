<?php

declare(strict_types=1);

namespace Drupal\astro_community\Controller;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Заголовок страницы формы комментария/ответа.
 */
final class ReplyTitle {

  /**
   * Возвращает заголовок в зависимости от наличия родительского комментария.
   */
  public function title(EntityInterface $entity, $pid = NULL): TranslatableMarkup {
    return $pid
      ? new TranslatableMarkup('Ответить на комментарий')
      : new TranslatableMarkup('Оставить комментарий');
  }

}
