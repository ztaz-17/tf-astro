<?php

declare(strict_types=1);

namespace Drupal\astro_forum\Form;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Настройки форума: антифлуд, стоп-слова, правила и капча.
 */
final class ForumSettingsForm extends ConfigFormBase {

  /**
   * Конструктор.
   */
  public function __construct(
    ConfigFactoryInterface $config_factory,
    TypedConfigManagerInterface $typed_config_manager,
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
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['astro_forum.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'astro_forum_settings_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('astro_forum.settings');
    $stopWords = $config->get('stop_words');
    $stopWordsText = is_array($stopWords) ? implode("\n", $stopWords) : (string) $stopWords;

    $form['#prefix'] = '<div class="astro-forum-settings">';
    $form['#suffix'] = '</div>';

    $form['intro'] = [
      '#markup' => '<p>' . $this->t('Антиспам, правила и капча при создании тем. Ответы проверяются настройками из «Комментарии и обсуждения».') . '</p>',
    ];

    $form['anti_spam'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Антиспам темы'),
    ];
    $form['anti_spam']['min_title'] = [
      '#type' => 'number',
      '#title' => $this->t('Минимальная длина заголовка, знаков'),
      '#default_value' => (int) $config->get('min_title'),
      '#min' => 1,
      '#step' => 1,
      '#required' => TRUE,
      '#description' => $this->t('Заголовок короче этого значения не даст создать тему. Стартовое значение - 10 знаков.'),
    ];
    $form['anti_spam']['min_body'] = [
      '#type' => 'number',
      '#title' => $this->t('Минимальная длина текста темы, знаков'),
      '#default_value' => (int) $config->get('min_body'),
      '#min' => 1,
      '#step' => 1,
      '#required' => TRUE,
      '#description' => $this->t('Текст темы короче этого значения не даст создать тему. Стартовое значение - 30 знаков.'),
    ];
    $form['anti_spam']['max_links'] = [
      '#type' => 'number',
      '#title' => $this->t('Максимум ссылок в теме'),
      '#default_value' => (int) $config->get('max_links'),
      '#min' => 0,
      '#step' => 1,
      '#required' => TRUE,
      '#description' => $this->t('0 - ссылки в темах запрещены. Стартовое значение - 2.'),
    ];

    $form['stop_words_fieldset'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Стоп-слова'),
    ];
    $form['stop_words_fieldset']['stop_words'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Стоп-слова'),
      '#default_value' => $stopWordsText,
      '#rows' => 6,
      '#description' => $this->t('По одному слову или фразе в строке; регистр не важен. Стартовый список - спам-маркеры. Не вносите слова из обычных обсуждений книг; мат и оскорбления добавляет редактор.'),
    ];

    $form['flood'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Антифлуд и повторы'),
    ];
    $form['flood']['flood_limit'] = [
      '#type' => 'number',
      '#title' => $this->t('Лимит тем за окно'),
      '#default_value' => (int) $config->get('flood_limit'),
      '#min' => 1,
      '#step' => 1,
      '#required' => TRUE,
      '#description' => $this->t('Сколько тем один автор может создать за окно антифлуда. Стартовое значение - 3.'),
    ];
    $form['flood']['flood_window'] = [
      '#type' => 'number',
      '#title' => $this->t('Окно антифлуда, сек.'),
      '#default_value' => (int) $config->get('flood_window'),
      '#min' => 1,
      '#step' => 1,
      '#required' => TRUE,
      '#description' => $this->t('Сколько секунд действует лимит. 300 секунд - 5 минут.'),
    ];
    $form['flood']['duplicate_window'] = [
      '#type' => 'number',
      '#title' => $this->t('Окно повторов, сек.'),
      '#default_value' => (int) $config->get('duplicate_window'),
      '#min' => 0,
      '#step' => 1,
      '#required' => TRUE,
      '#description' => $this->t('В течение этого времени тема с тем же заголовком или текстом от того же автора считается повтором. 0 - не проверять.'),
    ];

    $form['rules'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Проверка и правила'),
    ];
    $form['rules']['topic_captcha'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Спрашивать пример при создании темы'),
      '#default_value' => (bool) $config->get('topic_captcha'),
      '#description' => $this->t('Простая арифметика с подписью HMAC, показывается всем авторам при создании темы. На ответы не распространяется. Капча не заменяет антиспам.'),
    ];
    $form['rules']['rules_version'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Версия правил'),
      '#default_value' => (string) $config->get('rules_version'),
      '#maxlength' => 32,
      '#required' => TRUE,
      '#description' => $this->t('При обновлении правил поднимите версию: согласие спросят заново. Стартовое значение - 1.'),
    ];
    $form['rules']['rules_hint'] = [
      '#markup' => '<p class="description">' . $this->t('Правила форума - страница /rules (пока черновик). Согласие хранится в user.data: astro_forum.rules_accepted с версией правил.') . '</p>',
    ];

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);

    $minTitle = (int) $form_state->getValue('min_title');
    $minBody = (int) $form_state->getValue('min_body');
    $maxLinks = (int) $form_state->getValue('max_links');
    $floodLimit = (int) $form_state->getValue('flood_limit');
    $floodWindow = (int) $form_state->getValue('flood_window');
    $duplicateWindow = (int) $form_state->getValue('duplicate_window');

    if ($minTitle < 1) {
      $form_state->setErrorByName('min_title', $this->t('Минимальная длина заголовка должна быть не меньше 1.'));
    }
    if ($minBody < 1) {
      $form_state->setErrorByName('min_body', $this->t('Минимальная длина текста должна быть не меньше 1.'));
    }
    if ($maxLinks < 0) {
      $form_state->setErrorByName('max_links', $this->t('Максимум ссылок не может быть отрицательным.'));
    }
    if ($floodLimit < 1) {
      $form_state->setErrorByName('flood_limit', $this->t('Лимит тем за окно должен быть не меньше 1.'));
    }
    if ($floodWindow < 1) {
      $form_state->setErrorByName('flood_window', $this->t('Окно антифлуда должно быть не меньше 1 секунды.'));
    }
    if ($duplicateWindow < 0) {
      $form_state->setErrorByName('duplicate_window', $this->t('Окно повторов не может быть отрицательным.'));
    }
    if (trim((string) $form_state->getValue('rules_version')) === '') {
      $form_state->setErrorByName('rules_version', $this->t('Укажите версию правил.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $rawStopWords = (string) $form_state->getValue('stop_words');
    $words = [];
    foreach (preg_split('/\R/u', $rawStopWords) ?: [] as $line) {
      $word = mb_strtolower(trim($line), 'UTF-8');
      if ($word !== '' && !in_array($word, $words, TRUE)) {
        $words[] = $word;
      }
    }

    $this->config('astro_forum.settings')
      ->set('min_title', max(1, (int) $form_state->getValue('min_title')))
      ->set('min_body', max(1, (int) $form_state->getValue('min_body')))
      ->set('max_links', max(0, (int) $form_state->getValue('max_links')))
      ->set('stop_words', $words)
      ->set('flood_limit', max(1, (int) $form_state->getValue('flood_limit')))
      ->set('flood_window', max(1, (int) $form_state->getValue('flood_window')))
      ->set('duplicate_window', max(0, (int) $form_state->getValue('duplicate_window')))
      ->set('topic_captcha', (bool) $form_state->getValue('topic_captcha'))
      ->set('rules_version', trim((string) $form_state->getValue('rules_version')))
      ->save();

    parent::submitForm($form, $form_state);
  }

}
