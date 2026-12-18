<?php

declare(strict_types=1);

namespace Drupal\astro_community\Form;

use Drupal\comment\CommentForm;
use Drupal\comment\CommentInterface;

/**
 * Форма комментария с уникальным ID для встроенных форм ответа.
 *
 * На странице материала одновременно живут основная форма и формы ответа.
 * Ядро выбирает обрабатываемую форму по form_id + form_build_id; если у всех
 * форм один form_id, при отправке одной Form API обрабатывает кэш несколько
 * раз и создаёт лишние комментарии. Поэтому у формы ответа свой form_id.
 */
final class AstroCommentForm extends CommentForm {

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    $form_id = parent::getFormId();
    $entity = $this->entity;
    if ($entity instanceof CommentInterface && $entity->isNew()) {
      $parent = $entity->getParentComment();
      if ($parent instanceof CommentInterface) {
        return $form_id . '_reply_' . (int) $parent->id();
      }
    }

    return $form_id;
  }

}
