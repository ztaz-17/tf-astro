<?php

declare(strict_types=1);

namespace Drupal\astro_community\Form;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Настройки сообщества: окно правки, антиспам и премодерация.
 */
final class CommunitySettingsForm extends ConfigFormBase {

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
    return ['astro_community.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'astro_community_settings_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('astro_community.settings');
    $stopWords = $config->get('stop_words');
    $stopWordsText = is_array($stopWords) ? implode("\n", $stopWords) : (string) $stopWords;

    $form['#prefix'] = '<div class="astro-community-settings">';
    $form['#suffix'] = '</div>';

    $form['intro'] = [
      '#markup' => '<p>' . $this->t('Правила публикации, антиспам и окно редактирования. Настройки действуют для всех комментариев на сайте.') . '</p>',
    ];

    $form['rules'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Правила публикации'),
    ];

    $form['edit_window'] = [
      '#type' => 'number',
      '#title' => $this->t('Окно редактирования и удаления, сек.'),
      '#default_value' => (int) $config->get('edit_window'),
      '#min' => 0,
      '#step' => 1,
      '#required' => TRUE,
      '#description' => $this->t('Сколько секунд после публикации автор может редактировать и удалять свой комментарий. Модераторы и администраторы могут делать это всегда. 900 секунд - 15 минут.'),
    ];

    $form['premoderate_new'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Проверять комментарии новых читателей'),
      '#default_value' => (bool) $config->get('premoderate_new'),
      '#description' => $this->t('Если включено, комментарии читателей без права «пропускать проверку комментариев» ждут одобрения модератором. Если выключено, комментарии публикуются сразу, а модератор разбирает жалобы постфактум.'),
    ];

    $form['antispam'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Антиспам'),
    ];

    $form['min_length'] = [
      '#type' => 'number',
      '#title' => $this->t('Минимальная длина комментария, знаков'),
      '#default_value' => (int) $config->get('min_length'),
      '#min' => 1,
      '#step' => 1,
      '#required' => TRUE,
      '#description' => $this->t('Короткие комментарии не отправляются. Считаются знаки без пробелов по краям.'),
    ];

    $form['max_links'] = [
      '#type' => 'number',
      '#title' => $this->t('Максимум ссылок в комментарии'),
      '#default_value' => (int) $config->get('max_links'),
      '#min' => 0,
      '#step' => 1,
      '#required' => TRUE,
      '#description' => $this->t('Считаются ссылки http(s) и www. Значение 0 запрещает ссылки полностью.'),
    ];

    $form['stop_words'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Стоп-слова'),
      '#default_value' => $stopWordsText,
      '#rows' => 6,
      '#description' => $this->t('Слова и фразы, при которых комментарий не отправляется. По одному в строке или через запятую; регистр не важен. Список не показывается читателям. Не добавляйте слова, которые встречаются в обычных обсуждениях книг и науки.'),
    ];

    $form['flood_limit'] = [
      '#type' => 'number',
      '#title' => $this->t('Лимит комментариев за окно'),
      '#default_value' => (int) $config->get('flood_limit'),
      '#min' => 1,
      '#step' => 1,
      '#required' => TRUE,
      '#description' => $this->t('Не больше стольких комментариев за указанное окно с одного аккаунта.'),
    ];

    $form['flood_window'] = [
      '#type' => 'number',
      '#title' => $this->t('Окно антифлуда, сек.'),
      '#default_value' => (int) $config->get('flood_window'),
      '#min' => 1,
      '#step' => 1,
      '#required' => TRUE,
      '#description' => $this->t('Период в секундах, за который считается лимит комментариев.'),
    ];

    $form['duplicate_window'] = [
      '#type' => 'number',
      '#title' => $this->t('Окно повторов, сек.'),
      '#default_value' => (int) $config->get('duplicate_window'),
      '#min' => 0,
      '#step' => 1,
      '#required' => TRUE,
      '#description' => $this->t('Сколько секунд одинаковый текст считается повтором и не отправляется. 0 - не проверять повторы.'),
    ];

    $form['hints'] = [
      '#type' => 'details',
      '#title' => $this->t('Как работают ограничения'),
      '#open' => FALSE,
      'text' => [
        '#markup' => '<ul>'
          . '<li>' . $this->t('Сообщения об ограничениях показываются под формой и не раскрывают стоп-лист и точные пороги, кроме длины и числа ссылок.') . '</li>'
          . '<li>' . $this->t('Стоп-лист и лимиты не заменяют модерацию: жалобы и очередь жалоб остаются в разделе модерации.') . '</li>'
          . '<li>' . $this->t('Окно редактирования считается от момента публикации комментария, а не от последнего изменения.') . '</li>'
          . '<li>' . $this->t('Если включена премодерация, после отправки показывается сообщение «Комментарий отправлен на проверку», а не ошибка.') . '</li>'
          . '</ul>',
      ],
    ];

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);

    foreach (['edit_window', 'min_length', 'max_links', 'flood_limit', 'flood_window', 'duplicate_window'] as $field) {
      $value = $form_state->getValue($field);
      if ($value === '' || $value === NULL || !preg_match('/^\d+$/', (string) $value)) {
        $form_state->setErrorByName($field, $this->t('Введите целое неотрицательное число.'));
      }
    }
    if ((int) $form_state->getValue('min_length') < 1) {
      $form_state->setErrorByName('min_length', $this->t('Минимальная длина должна быть не меньше 1 знака.'));
    }
    if ((int) $form_state->getValue('flood_limit') < 1) {
      $form_state->setErrorByName('flood_limit', $this->t('Лимит комментариев должен быть не меньше 1.'));
    }
    if ((int) $form_state->getValue('flood_window') < 1) {
      $form_state->setErrorByName('flood_window', $this->t('Окно антифлуда должно быть не меньше 1 секунды.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $stopWordsRaw = (string) $form_state->getValue('stop_words');
    $parts = preg_split('/[\r\n,]+/u', $stopWordsRaw) ?: [];
    $stopWords = [];
    foreach ($parts as $part) {
      $part = mb_strtolower(trim($part));
      if ($part !== '') {
        $stopWords[] = $part;
      }
    }
    $stopWords = array_values(array_unique($stopWords));

    $this->config('astro_community.settings')
      ->set('edit_window', max(0, (int) $form_state->getValue('edit_window')))
      ->set('min_length', max(1, (int) $form_state->getValue('min_length')))
      ->set('max_links', max(0, (int) $form_state->getValue('max_links')))
      ->set('flood_limit', max(1, (int) $form_state->getValue('flood_limit')))
      ->set('flood_window', max(1, (int) $form_state->getValue('flood_window')))
      ->set('duplicate_window', max(0, (int) $form_state->getValue('duplicate_window')))
      ->set('premoderate_new', (bool) $form_state->getValue('premoderate_new'))
      ->set('stop_words', $stopWords)
      ->save();

    parent::submitForm($form, $form_state);
  }

}
