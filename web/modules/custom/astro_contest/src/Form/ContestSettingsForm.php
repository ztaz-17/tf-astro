<?php

declare(strict_types=1);

namespace Drupal\astro_contest\Form;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\astro_contest\Service\ContestManager;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Настройки конкурсов: /admin/config/astro/contests.
 *
 * Веса жюри и голосования для смешанной модели, ограничения голосования
 * (возраст аккаунта, частота смены голоса), критерии по умолчанию и лимиты
 * заявок (длина описания, размер файла, число работ на конкурс).
 */
final class ContestSettingsForm extends ConfigFormBase {

  /**
   * Конструктор формы.
   */
  public function __construct(
    ConfigFactoryInterface $config_factory,
    TypedConfigManagerInterface $typed_config_manager,
    private readonly ContestManager $manager,
  ) {
    parent::__construct($config_factory, $typed_config_manager);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('config.factory'),
      $container->get('config.typed'),
      $container->get('astro_contest.manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return [ContestManager::SETTINGS_NAME];
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'astro_contest_settings_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $settings = $this->manager->settings();

    $form['intro'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('Общие правила конкурсов. Номинации, сроки, статус и модель оценки задаются в каждом конкурсе отдельно; критерии жюри и слепая оценка - в полях конкурса.'),
    ];

    $form['results'] = [
      '#type' => 'details',
      '#title' => 'Итоги и веса',
      '#open' => TRUE,
    ];
    $form['results']['jury_weight'] = [
      '#type' => 'number',
      '#title' => 'Вес балла жюри',
      '#min' => 0,
      '#max' => 100,
      '#step' => 1,
      '#default_value' => (int) $settings['jury_weight'],
      '#description' => 'Для смешанной модели. Вместе с весом голосов задаёт пропорцию; сумма не обязана быть 100 - итог нормируется.',
      '#required' => TRUE,
    ];
    $form['results']['vote_weight'] = [
      '#type' => 'number',
      '#title' => 'Вес голосов читателей',
      '#min' => 0,
      '#max' => 100,
      '#step' => 1,
      '#default_value' => (int) $settings['vote_weight'],
      '#description' => 'Для смешанной модели. Например, 60 и 40: балл жюри важнее голосов.',
      '#required' => TRUE,
    ];

    $form['voting'] = [
      '#type' => 'details',
      '#title' => 'Голосование',
      '#open' => TRUE,
    ];
    $form['voting']['vote_min_account_age_hours'] = [
      '#type' => 'number',
      '#title' => 'Минимальный возраст аккаунта для голосования, часов',
      '#min' => 0,
      '#step' => 1,
      '#default_value' => (int) $settings['vote_min_account_age_hours'],
      '#description' => '0 - ограничение выключено. Если задано, свежие аккаунты не смогут голосовать, пока не пройдёт указанное время.',
    ];
    $form['voting']['vote_change_limit'] = [
      '#type' => 'number',
      '#title' => 'Сколько раз можно сменить голос за окно',
      '#min' => 0,
      '#step' => 1,
      '#default_value' => (int) $settings['vote_change_limit'],
      '#description' => 'Защита от накрутки: после лимита смен голоса в пределах окна смена блокируется до его окончания. 0 - без ограничения.',
    ];
    $form['voting']['vote_change_window'] = [
      '#type' => 'number',
      '#title' => 'Окно ограничения смены голоса, секунд',
      '#min' => 60,
      '#step' => 60,
      '#default_value' => (int) $settings['vote_change_window'],
      '#description' => 'По умолчанию 3600 секунд (час).',
    ];

    $form['jury'] = [
      '#type' => 'details',
      '#title' => 'Жюри',
      '#open' => TRUE,
    ];
    $form['jury']['default_criteria'] = [
      '#type' => 'textarea',
      '#title' => 'Критерии оценки по умолчанию',
      '#default_value' => (string) $settings['default_criteria'],
      '#rows' => 4,
      '#description' => 'По одному в строке в формате «Название|максимальный балл». Используются, если у конкурса не заполнено поле «Критерии оценки».',
    ];

    $form['entries'] = [
      '#type' => 'details',
      '#title' => 'Заявки',
      '#open' => TRUE,
    ];
    $form['entries']['entry_max_length'] = [
      '#type' => 'number',
      '#title' => 'Максимальная длина описания работы, знаков',
      '#min' => 1,
      '#step' => 1,
      '#default_value' => (int) $settings['entry_max_length'],
      '#description' => 'По умолчанию 10 000 знаков.',
    ];
    $form['entries']['entry_max_file_mb'] = [
      '#type' => 'number',
      '#title' => 'Максимальный размер файла работы, МБ',
      '#min' => 1,
      '#step' => 1,
      '#default_value' => (int) $settings['entry_max_file_mb'],
      '#description' => 'По умолчанию 15 МБ. Допустимые форматы: PDF, JPG, PNG, WebP.',
    ];
    $form['entries']['entry_limit_per_contest'] = [
      '#type' => 'number',
      '#title' => 'Лимит работ от одного участника на конкурс',
      '#min' => 0,
      '#step' => 1,
      '#default_value' => (int) $settings['entry_limit_per_contest'],
      '#description' => 'По умолчанию 3 работы. 0 - без ограничения.',
    ];

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);
    $juryWeight = (int) $form_state->getValue('jury_weight');
    $voteWeight = (int) $form_state->getValue('vote_weight');
    if ($juryWeight < 0 || $juryWeight > 100) {
      $form_state->setErrorByName('jury_weight', $this->t('Вес балла жюри должен быть от 0 до 100.'));
    }
    if ($voteWeight < 0 || $voteWeight > 100) {
      $form_state->setErrorByName('vote_weight', $this->t('Вес голосов должен быть от 0 до 100.'));
    }
    if ($juryWeight + $voteWeight <= 0) {
      $form_state->setErrorByName('jury_weight', $this->t('Хотя бы один вес должен быть больше нуля.'));
    }
    if ((int) $form_state->getValue('vote_change_window') < 60) {
      $form_state->setErrorByName('vote_change_window', $this->t('Окно ограничения смены голоса - не меньше 60 секунд.'));
    }
    if ((int) $form_state->getValue('entry_max_length') < 1) {
      $form_state->setErrorByName('entry_max_length', $this->t('Длина описания должна быть больше нуля.'));
    }
    if ((int) $form_state->getValue('entry_max_file_mb') < 1) {
      $form_state->setErrorByName('entry_max_file_mb', $this->t('Размер файла должен быть больше нуля.'));
    }
    if ((int) $form_state->getValue('entry_limit_per_contest') < 0) {
      $form_state->setErrorByName('entry_limit_per_contest', $this->t('Лимит работ не может быть отрицательным.'));
    }

    // Проверяем критерии по умолчанию: каждая непустая строка «Название|макс».
    $lines = preg_split('/\r\n|\r|\n/', (string) $form_state->getValue('default_criteria')) ?: [];
    $hasValid = FALSE;
    foreach ($lines as $number => $line) {
      $line = trim($line);
      if ($line === '') {
        continue;
      }
      $parts = explode('|', $line, 2);
      $title = trim($parts[0]);
      if ($title === '') {
        $form_state->setErrorByName('default_criteria', $this->t('Строка @line: укажите название критерия перед «|».', ['@line' => $number + 1]));
        continue;
      }
      if (isset($parts[1]) && trim($parts[1]) !== '') {
        $max = trim($parts[1]);
        if (!ctype_digit($max) || (int) $max < 1 || (int) $max > 100) {
          $form_state->setErrorByName('default_criteria', $this->t('Строка @line: максимальный балл - целое число от 1 до 100.', ['@line' => $number + 1]));
          continue;
        }
      }
      $hasValid = TRUE;
    }
    if (!$hasValid) {
      $form_state->setErrorByName('default_criteria', $this->t('Добавьте хотя бы один критерий оценки.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $criteria = '';
    $lines = preg_split('/\r\n|\r|\n/', (string) $form_state->getValue('default_criteria')) ?: [];
    $clean = [];
    foreach ($lines as $line) {
      $line = trim($line);
      if ($line !== '') {
        $clean[] = $line;
      }
    }
    $criteria = implode("\n", $clean);

    $this->config(ContestManager::SETTINGS_NAME)
      ->set('jury_weight', (int) $form_state->getValue('jury_weight'))
      ->set('vote_weight', (int) $form_state->getValue('vote_weight'))
      ->set('vote_min_account_age_hours', max(0, (int) $form_state->getValue('vote_min_account_age_hours')))
      ->set('vote_change_limit', max(0, (int) $form_state->getValue('vote_change_limit')))
      ->set('vote_change_window', max(60, (int) $form_state->getValue('vote_change_window')))
      ->set('default_criteria', $criteria)
      ->set('entry_max_length', max(1, (int) $form_state->getValue('entry_max_length')))
      ->set('entry_max_file_mb', max(1, (int) $form_state->getValue('entry_max_file_mb')))
      ->set('entry_limit_per_contest', max(0, (int) $form_state->getValue('entry_limit_per_contest')))
      ->save();

    $this->messenger()->addStatus($this->t('Настройки конкурсов сохранены.'));
  }

}
