<?php

declare(strict_types=1);

namespace Drupal\astro_contest\Form;

use Drupal\Core\Form\FormBase;

/**
 * База для форм, у которых на одной странице может быть несколько экземпляров.
 *
 * Form API различает отправленную форму по form_id. Если на странице две
 * одинаковые формы (например, по форме голосования на номинацию или кнопки
 * действий в каждой карточке очереди), одинаковый form_id заставил бы
 * обработать обе. Поэтому экземпляр получает уникальный form_id через
 * setFormId(), а страница строит формы через хелпер
 * _astro_contest_build_form().
 */
abstract class DynamicFormBase extends FormBase {

  /**
   * Уникальный ID экземпляра формы.
   */
  protected string $dynamicFormId = '';

  /**
   * Задаёт уникальный ID формы.
   */
  public function setFormId(string $formId): static {
    $this->dynamicFormId = $formId !== '' ? $formId : $this->defaultFormId();
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return $this->dynamicFormId !== '' ? $this->dynamicFormId : $this->defaultFormId();
  }

  /**
   * Базовый ID формы, если уникальный не задан.
   */
  abstract protected function defaultFormId(): string;

}
