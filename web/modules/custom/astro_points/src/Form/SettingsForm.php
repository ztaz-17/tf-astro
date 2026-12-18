<?php

declare(strict_types=1);

namespace Drupal\astro_points\Form;

use Drupal\Component\Utility\Html;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Форма настроек баллов, суточных лимитов и уровней.
 */
final class SettingsForm extends ConfigFormBase {

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('config.factory'),
      $container->get('config.typed'),
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['astro_points.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'astro_points_settings_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('astro_points.settings');
    $actions = $config->get('actions');
    $actions = is_array($actions) ? $actions : [];
    $levels = $config->get('levels');
    $levels = is_array($levels) ? array_values($levels) : [];
    if ($levels === []) {
      $levels = [['threshold' => 0, 'name' => '']];
    }

    $form['actions_help'] = [
      '#markup' => '<p>' . $this->t('Баллы начисляются за действия. Суточный лимит ограничивает число начислений одного действия одному пользователю за календарные сутки сайта; 0 — без ограничения. Баллы за удалённый или скрытый модератором контент не начисляются.') . '</p>',
    ];

    $form['points_actions'] = [
      '#type' => 'table',
      '#tree' => TRUE,
      '#header' => [
        $this->t('Действие'),
        $this->t('Баллы'),
        $this->t('Суточный лимит'),
      ],
      '#empty' => $this->t('Действия не настроены.'),
    ];
    foreach ($actions as $name => $action) {
      if (!is_array($action)) {
        continue;
      }
      $label = (string) ($action['label'] ?? $name);
      $form['points_actions'][$name] = [
        'label' => [
          '#markup' => Html::escape($label) . ' <small><code>' . Html::escape((string) $name) . '</code></small>',
        ],
        'points' => [
          '#type' => 'number',
          '#title' => $this->t('Баллы за действие @name', ['@name' => $label]),
          '#title_display' => 'invisible',
          '#default_value' => (int) ($action['points'] ?? 0),
          '#min' => 0,
          '#step' => 1,
          '#required' => TRUE,
          '#element_validate' => [[$this, 'validateNonNegativeInteger']],
        ],
        'limit' => [
          '#type' => 'number',
          '#title' => $this->t('Суточный лимит для действия @name', ['@name' => $label]),
          '#title_display' => 'invisible',
          '#default_value' => (int) ($action['limit'] ?? 0),
          '#min' => 0,
          '#step' => 1,
          '#required' => TRUE,
          '#element_validate' => [[$this, 'validateNonNegativeInteger']],
        ],
      ];
    }

    $form['levels_help'] = [
      '#markup' => '<p>' . $this->t('Уровень определяется по сумме баллов: берётся самый высокий порог, который не превышает сумму. Уровни нумеруются по возрастанию порога, начиная с 1; нижний уровень должен иметь порог 0.') . '</p>',
    ];

    $form['levels'] = [
      '#type' => 'table',
      '#tree' => TRUE,
      '#header' => [
        $this->t('Порог баллов'),
        $this->t('Название уровня'),
      ],
      '#empty' => $this->t('Уровни не настроены.'),
    ];
    foreach ($levels as $index => $level) {
      $level = is_array($level) ? $level : [];
      $form['levels'][$index] = [
        'threshold' => [
          '#type' => 'number',
          '#title' => $this->t('Порог баллов для уровня @number', ['@number' => $index + 1]),
          '#title_display' => 'invisible',
          '#default_value' => (int) ($level['threshold'] ?? 0),
          '#min' => 0,
          '#step' => 1,
          '#required' => TRUE,
          '#element_validate' => [[$this, 'validateNonNegativeInteger']],
        ],
        'name' => [
          '#type' => 'textfield',
          '#title' => $this->t('Название уровня @number', ['@number' => $index + 1]),
          '#title_display' => 'invisible',
          '#default_value' => (string) ($level['name'] ?? ''),
          '#maxlength' => 64,
          '#required' => TRUE,
        ],
      ];
    }

    return parent::buildForm($form, $form_state);
  }

  /**
   * Проверяет, что значение — целое неотрицательное число.
   */
  public function validateNonNegativeInteger(array &$element, FormStateInterface $form_state): void {
    $value = $element['#value'] ?? NULL;
    if ($value === NULL || $value === '') {
      // Пустое значение отловит #required.
      return;
    }
    if (!preg_match('/^\d+$/', (string) $value)) {
      $form_state->setError($element, $this->t('Введите целое число 0 или больше.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);

    $levels = $form_state->getValue('levels');
    if (!is_array($levels)) {
      return;
    }

    $thresholdOwners = [];
    foreach ($levels as $key => $level) {
      if (!is_array($level)) {
        continue;
      }

      if (trim((string) ($level['name'] ?? '')) === '') {
        $form_state->setError($form['levels'][$key]['name'], $this->t('Укажите название уровня.'));
      }

      $rawThreshold = $level['threshold'] ?? '';
      if (is_int($rawThreshold) || (is_string($rawThreshold) && preg_match('/^\d+$/', $rawThreshold))) {
        $threshold = (int) $rawThreshold;
        if (isset($thresholdOwners[$threshold])) {
          $form_state->setError($form['levels'][$key]['threshold'], $this->t('Пороги уровней не должны повторяться.'));
        }
        $thresholdOwners[$threshold] = $key;
      }
    }

    if ($thresholdOwners !== []) {
      $minThreshold = min(array_keys($thresholdOwners));
      if ($minThreshold !== 0) {
        $minKey = $thresholdOwners[$minThreshold];
        $form_state->setError($form['levels'][$minKey]['threshold'], $this->t('Самый нижний уровень должен иметь порог 0 баллов.'));
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $config = $this->config('astro_points.settings');

    $existingActions = $config->get('actions');
    $existingActions = is_array($existingActions) ? $existingActions : [];
    $submittedActions = $form_state->getValue('points_actions');
    $submittedActions = is_array($submittedActions) ? $submittedActions : [];

    $actions = [];
    foreach ($existingActions as $name => $existing) {
      $submitted = $submittedActions[$name] ?? [];
      $actions[$name] = [
        'label' => (string) ($existing['label'] ?? $name),
        'points' => (int) ($submitted['points'] ?? 0),
        'limit' => (int) ($submitted['limit'] ?? 0),
      ];
    }
    $config->set('actions', $actions);

    $submittedLevels = $form_state->getValue('levels');
    $submittedLevels = is_array($submittedLevels) ? $submittedLevels : [];
    $levels = [];
    foreach ($submittedLevels as $level) {
      if (!is_array($level)) {
        continue;
      }
      $levels[] = [
        'threshold' => (int) ($level['threshold'] ?? 0),
        'name' => trim((string) ($level['name'] ?? '')),
      ];
    }
    usort($levels, static fn (array $a, array $b): int => $a['threshold'] <=> $b['threshold']);
    $config->set('levels', $levels);

    $config->save();
    $this->messenger()->addStatus($this->t('Настройки геймификации сохранены.'));
  }

}
