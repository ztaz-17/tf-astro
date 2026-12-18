<?php

declare(strict_types=1);

namespace Drupal\astro_home\Form;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\file\FileUsage\FileUsageInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\file\FileInterface;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Форма настроек главной страницы: блоки, тексты, ссылки, изображения, даты.
 *
 * Блоки хранятся в astro_home.settings под ключом blocks (hero, features, quiz,
 * community). Порядок вывода задаётся весом; блок выводится, только если он
 * включён и сегодняшняя дата сайта попадает в диапазон date_start..date_end.
 */
final class HomeSettingsForm extends ConfigFormBase {

  /**
   * Машинные имена блоков и их веса по умолчанию.
   */
  private const BLOCK_DEFAULTS = [
    'hero' => 0,
    'features' => 10,
    'quiz' => 20,
    'community' => 30,
  ];

  /**
   * Сколько карточек фич и показателей hero редактируется в форме.
   */
  private const FEATURE_ITEMS = 4;
  private const HERO_META = 3;

  /**
   * Допустимые расширения обложек.
   */
  private const IMAGE_EXTENSIONS = 'png gif jpg jpeg webp';

  /**
   * Конструктор.
   */
  public function __construct(
    ConfigFactoryInterface $config_factory,
    TypedConfigManagerInterface $typed_config_manager,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly FileUsageInterface $fileUsage,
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
      $container->get('entity_type.manager'),
      $container->get('file.usage'),
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['astro_home.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'astro_home_settings_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $blocksConfig = $this->config('astro_home.settings')->get('blocks');
    $blocksConfig = is_array($blocksConfig) ? $blocksConfig : [];
    $hero = $this->blockConfig($blocksConfig, 'hero');
    $features = $this->blockConfig($blocksConfig, 'features');
    $quiz = $this->blockConfig($blocksConfig, 'quiz');
    $community = $this->blockConfig($blocksConfig, 'community');

    $form['intro'] = [
      '#markup' => '<p>' . $this->t('Блоки выводятся на главной в порядке веса: меньше вес — выше блок. Блок показывается, только если он включён и дата сайта попадает в диапазон публикации; пустая дата — без ограничения. Ссылки можно задавать внутренним путём (например, /shop) или полным URL (https://…): внутренние пути строятся через Drupal и работают под /tf/.') . '</p>',
    ];

    $form['home_tabs'] = [
      '#type' => 'vertical_tabs',
    ];

    $form['hero'] = $this->baseBlockElement($this->t('Hero — первый экран'), $hero, self::BLOCK_DEFAULTS['hero'])
      + $this->heroElements($hero);
    $form['features'] = $this->baseBlockElement($this->t('«Войди во вселенную» — карточки'), $features, self::BLOCK_DEFAULTS['features'])
      + $this->featuresElements($features);
    $form['quiz'] = $this->baseBlockElement($this->t('Квиз-баннер'), $quiz, self::BLOCK_DEFAULTS['quiz'])
      + $this->quizElements($quiz);
    $form['community'] = $this->baseBlockElement($this->t('«Что происходит на станции»'), $community, self::BLOCK_DEFAULTS['community'])
      + $this->communityElements($community);

    return parent::buildForm($form, $form_state);
  }

  /**
   * Общие поля блока: включение, вес, даты публикации.
   */
  private function baseBlockElement(TranslatableMarkup $title, array $block, int $defaultWeight): array {
    return [
      '#type' => 'details',
      '#title' => $title,
      '#group' => 'home_tabs',
      '#tree' => TRUE,
      'enabled' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Показывать блок'),
        '#default_value' => !empty($block['enabled']),
      ],
      'weight' => [
        '#type' => 'number',
        '#title' => $this->t('Вес (порядок вывода)'),
        '#description' => $this->t('Блоки выводятся по возрастанию веса.'),
        '#default_value' => (int) ($block['weight'] ?? $defaultWeight),
        '#min' => -100,
        '#max' => 100,
        '#step' => 1,
        '#required' => TRUE,
      ],
      'date_start' => [
        '#type' => 'textfield',
        '#title' => $this->t('Дата начала публикации'),
        '#description' => $this->t('Формат ГГГГ-ММ-ДД. Пусто — без ограничения.'),
        '#default_value' => $this->text($block['date_start'] ?? ''),
        '#maxlength' => 10,
        '#size' => 12,
        '#attributes' => ['placeholder' => '2027-01-01', 'inputmode' => 'numeric'],
      ],
      'date_end' => [
        '#type' => 'textfield',
        '#title' => $this->t('Дата окончания публикации'),
        '#description' => $this->t('Формат ГГГГ-ММ-ДД. Пусто — без ограничения.'),
        '#default_value' => $this->text($block['date_end'] ?? ''),
        '#maxlength' => 10,
        '#size' => 12,
        '#attributes' => ['placeholder' => '2027-12-31', 'inputmode' => 'numeric'],
      ],
    ];
  }

  /**
   * Поля hero: тексты, кнопки, показатели, обложки.
   */
  private function heroElements(array $hero): array {
    $metaRows = $this->rows($hero['meta'] ?? [], self::HERO_META);

    $element = [];
    $element['eyebrow'] = $this->textElement($this->t('Надзаголовок'), $hero['eyebrow'] ?? '', 160);
    $element['title'] = $this->textElement($this->t('Заголовок (h1)'), $hero['title'] ?? '', 160, [
      '#description' => $this->t('Выводится как главный заголовок страницы. Обязателен, если блок включён.'),
    ]);
    $element['subtitle'] = $this->textElement($this->t('Подзаголовок'), $hero['subtitle'] ?? '', 200);
    $element['text'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Текст'),
      '#default_value' => $this->text($hero['text'] ?? ''),
      '#rows' => 4,
    ];
    $element['primary_label'] = $this->textElement($this->t('Главная кнопка: подпись'), $hero['primary_label'] ?? '', 80);
    $element['primary_url'] = $this->textElement($this->t('Главная кнопка: ссылка'), $hero['primary_url'] ?? '', 255, [
      '#description' => $this->t('Например, /shop или https://… . Пусто вместе с подписью — кнопки не будет.'),
    ]);
    $element['secondary_label'] = $this->textElement($this->t('Вторая кнопка: подпись'), $hero['secondary_label'] ?? '', 80);
    $element['secondary_url'] = $this->textElement($this->t('Вторая кнопка: ссылка'), $hero['secondary_url'] ?? '', 255, [
      '#description' => $this->t('Например, /read или https://… . Пусто вместе с подписью — кнопки не будет.'),
    ]);

    $element['meta'] = [
      '#type' => 'table',
      '#tree' => TRUE,
      '#caption' => $this->t('Показатели под кнопками (до трёх)'),
      '#header' => [
        $this->t('Значение'),
        $this->t('Подпись'),
      ],
      '#empty' => $this->t('Показатели не заданы.'),
    ];
    for ($i = 0; $i < self::HERO_META; $i++) {
      $row = $metaRows[$i] ?? [];
      $element['meta'][$i] = [
        'value' => [
          '#type' => 'textfield',
          '#title' => $this->t('Значение показателя @number', ['@number' => $i + 1]),
          '#title_display' => 'invisible',
          '#default_value' => $this->text($row['value'] ?? ''),
          '#maxlength' => 40,
          '#size' => 14,
        ],
        'label' => [
          '#type' => 'textfield',
          '#title' => $this->t('Подпись показателя @number', ['@number' => $i + 1]),
          '#title_display' => 'invisible',
          '#default_value' => $this->text($row['label'] ?? ''),
          '#maxlength' => 80,
          '#size' => 24,
        ],
      ];
    }

    $element['image_1'] = $this->imageElement($this->t('Первая обложка'), $hero['image_1'] ?? 0);
    $element['image_2'] = $this->imageElement($this->t('Вторая обложка'), $hero['image_2'] ?? 0);

    return $element;
  }

  /**
   * Поля фич: заголовок, текст и четыре карточки.
   */
  private function featuresElements(array $features): array {
    $itemRows = $this->rows($features['items'] ?? [], self::FEATURE_ITEMS);

    $element = [];
    $element['eyebrow'] = $this->textElement($this->t('Надзаголовок'), $features['eyebrow'] ?? '', 160);
    $element['title'] = $this->textElement($this->t('Заголовок'), $features['title'] ?? '', 160);
    $element['text'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Текст под заголовком'),
      '#default_value' => $this->text($features['text'] ?? ''),
      '#rows' => 2,
    ];

    $element['items'] = [
      '#type' => 'table',
      '#tree' => TRUE,
      '#caption' => $this->t('Карточки (иконки идут по порядку: вселенная, сообщество, конкурсы, паспорт)'),
      '#header' => [
        $this->t('Заголовок'),
        $this->t('Текст'),
        $this->t('Подпись ссылки'),
        $this->t('Ссылка'),
      ],
      '#empty' => $this->t('Карточки не заданы.'),
    ];
    for ($i = 0; $i < self::FEATURE_ITEMS; $i++) {
      $row = $itemRows[$i] ?? [];
      $element['items'][$i] = [
        'title' => [
          '#type' => 'textfield',
          '#title' => $this->t('Заголовок карточки @number', ['@number' => $i + 1]),
          '#title_display' => 'invisible',
          '#default_value' => $this->text($row['title'] ?? ''),
          '#maxlength' => 120,
          '#size' => 20,
        ],
        'text' => [
          '#type' => 'textfield',
          '#title' => $this->t('Текст карточки @number', ['@number' => $i + 1]),
          '#title_display' => 'invisible',
          '#default_value' => $this->text($row['text'] ?? ''),
          '#maxlength' => 400,
          '#size' => 28,
        ],
        'link_label' => [
          '#type' => 'textfield',
          '#title' => $this->t('Подпись ссылки карточки @number', ['@number' => $i + 1]),
          '#title_display' => 'invisible',
          '#default_value' => $this->text($row['link_label'] ?? ''),
          '#maxlength' => 80,
          '#size' => 16,
        ],
        'link_url' => [
          '#type' => 'textfield',
          '#title' => $this->t('Ссылка карточки @number', ['@number' => $i + 1]),
          '#title_display' => 'invisible',
          '#default_value' => $this->text($row['link_url'] ?? ''),
          '#maxlength' => 255,
          '#size' => 20,
        ],
      ];
    }

    return $element;
  }

  /**
   * Поля квиз-баннера.
   */
  private function quizElements(array $quiz): array {
    return [
      'eyebrow' => $this->textElement($this->t('Надзаголовок'), $quiz['eyebrow'] ?? '', 160),
      'title' => $this->textElement($this->t('Заголовок'), $quiz['title'] ?? '', 160),
      'text' => [
        '#type' => 'textarea',
        '#title' => $this->t('Текст'),
        '#default_value' => $this->text($quiz['text'] ?? ''),
        '#rows' => 3,
      ],
      'button_label' => $this->textElement($this->t('Подпись кнопки'), $quiz['button_label'] ?? '', 80),
      'url' => $this->textElement($this->t('Ссылка на квиз'), $quiz['url'] ?? '', 255, [
        '#description' => $this->t('Например, /quiz/kto-ty-iz-astrovityanki. По умолчанию - этот адрес.'),
      ]),
    ];
  }

  /**
   * Поля блока сообщества.
   */
  private function communityElements(array $community): array {
    $topicsCount = (int) ($community['topics_count'] ?? 4);
    $contestNid = (int) ($community['contest_nid'] ?? 0);

    return [
      'eyebrow' => $this->textElement($this->t('Надзаголовок'), $community['eyebrow'] ?? '', 160),
      'title' => $this->textElement($this->t('Заголовок'), $community['title'] ?? '', 160),
      'text' => [
        '#type' => 'textarea',
        '#title' => $this->t('Текст под заголовком'),
        '#default_value' => $this->text($community['text'] ?? ''),
        '#rows' => 2,
      ],
      'forum_url' => $this->textElement($this->t('Ссылка на форум'), $community['forum_url'] ?? '', 255, [
        '#description' => $this->t('Например, /forum. Пусто — ссылки на форум в блоке не будет.'),
      ]),
      'topics_count' => [
        '#type' => 'number',
        '#title' => $this->t('Сколько тем форума показывать'),
        '#description' => $this->t('От 1 до 10. Берутся последние опубликованные темы.'),
        '#default_value' => $topicsCount > 0 ? $topicsCount : 4,
        '#min' => 1,
        '#max' => 10,
        '#step' => 1,
      ],
      'contest_nid' => [
        '#type' => 'number',
        '#title' => $this->t('ID конкурса'),
        '#description' => $this->t('0 — автоматически выбрать последний опубликованный конкурс со статусом «Приём работ». ID — закрепить конкретный опубликованный конкурс в статусе «Приём работ»; если он недоступен или статус другой, блок покажет пустое состояние конкурса.'),
        '#default_value' => $contestNid,
        '#min' => 0,
        '#step' => 1,
      ],
      'contest_label' => $this->textElement($this->t('Надзаголовок карточки конкурса'), $community['contest_label'] ?? '', 80, [
        '#description' => $this->t('Например, «Конкурс». Пусто — надзаголовок не выводится.'),
      ]),
      'contest_button_label' => $this->textElement($this->t('Подпись кнопки конкурса'), $community['contest_button_label'] ?? '', 80, [
        '#description' => $this->t('Например, «Смотреть конкурс». Пусто — кнопки не будет.'),
      ]),
    ];
  }

  /**
   * Поле загрузки обложки (managed_file).
   */
  private function imageElement(TranslatableMarkup $title, mixed $fid): array {
    $fid = (int) $fid;
    return [
      '#type' => 'managed_file',
      '#title' => $title,
      '#description' => $this->t('Необязательно. Если не загрузить, на главной появятся обложки книг из раздела «Книги» или встроенные обложки. Форматы: PNG, GIF, JPG, JPEG, WebP.'),
      '#default_value' => $fid > 0 ? [$fid] : [],
      '#upload_location' => 'public://astro_home/',
      '#upload_validators' => [
        'FileExtension' => ['extensions' => self::IMAGE_EXTENSIONS],
        'FileIsImage' => [],
      ],
      '#accept' => 'image/png,image/jpeg,image/webp,image/gif',
    ];
  }

  /**
   * Текстовое поле с общими настройками.
   */
  private function textElement(mixed $title, mixed $default, int $maxlength = 255, array $extra = []): array {
    return [
      '#type' => 'textfield',
      '#title' => $title,
      '#default_value' => $this->text($default),
      '#maxlength' => $maxlength,
    ] + $extra;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);

    foreach (array_keys(self::BLOCK_DEFAULTS) as $key) {
      $this->validateCommon($form, $form_state, $key);
    }
    $this->validateHero($form, $form_state);
    $this->validateFeatures($form, $form_state);
    $this->validateQuiz($form, $form_state);
    $this->validateCommunity($form, $form_state);
  }

  /**
   * Проверяет вес и даты публикации блока.
   */
  private function validateCommon(array &$form, FormStateInterface $form_state, string $key): void {
    $block = $form_state->getValue($key);
    if (!is_array($block)) {
      return;
    }

    $start = trim((string) ($block['date_start'] ?? ''));
    $end = trim((string) ($block['date_end'] ?? ''));
    $startValid = $start === '' || $this->isValidDate($start);
    $endValid = $end === '' || $this->isValidDate($end);

    if (!$startValid) {
      $form_state->setError($form[$key]['date_start'], $this->t('Укажите дату начала в формате ГГГГ-ММ-ДД или оставьте поле пустым.'));
    }
    if (!$endValid) {
      $form_state->setError($form[$key]['date_end'], $this->t('Укажите дату окончания в формате ГГГГ-ММ-ДД или оставьте поле пустым.'));
    }
    if ($startValid && $endValid && $start !== '' && $end !== '' && $start > $end) {
      $form_state->setError($form[$key]['date_end'], $this->t('Дата окончания не может быть раньше даты начала.'));
    }

    $weight = filter_var($block['weight'] ?? '', FILTER_VALIDATE_INT);
    if ($weight === FALSE) {
      $form_state->setError($form[$key]['weight'], $this->t('Вес должен быть целым числом от -100 до 100.'));
    }
    elseif ($weight < -100 || $weight > 100) {
      $form_state->setError($form[$key]['weight'], $this->t('Вес должен быть в диапазоне от -100 до 100.'));
    }
  }

  /**
   * Проверяет поля hero.
   */
  private function validateHero(array &$form, FormStateInterface $form_state): void {
    $block = $form_state->getValue('hero');
    if (!is_array($block)) {
      return;
    }
    $enabled = !empty($block['enabled']);

    if ($enabled && trim((string) ($block['title'] ?? '')) === '') {
      $form_state->setError($form['hero']['title'], $this->t('Укажите заголовок hero (он выводится как h1) или отключите блок.'));
    }

    foreach ([['primary_label', 'primary_url'], ['secondary_label', 'secondary_url']] as [$labelKey, $urlKey]) {
      $label = trim((string) ($block[$labelKey] ?? ''));
      $url = trim((string) ($block[$urlKey] ?? ''));
      if ($label === '' && $url === '') {
        continue;
      }
      if ($label === '') {
        $form_state->setError($form['hero'][$labelKey], $this->t('Укажите подпись кнопки или очистите ссылку.'));
        continue;
      }
      if ($url === '') {
        $form_state->setError($form['hero'][$urlKey], $this->t('Укажите ссылку кнопки или очистите подпись.'));
        continue;
      }
      $this->checkLink($form['hero'][$urlKey], $url, $form_state);
    }

    $rows = $block['meta'] ?? [];
    if (is_array($rows)) {
      foreach ($rows as $index => $row) {
        if (!is_array($row)) {
          continue;
        }
        $value = trim((string) ($row['value'] ?? ''));
        $label = trim((string) ($row['label'] ?? ''));
        if ($value === '' && $label === '') {
          continue;
        }
        if ($value === '') {
          $target = $form['hero']['meta'][$index]['value'] ?? $form['hero']['meta'];
          $form_state->setError($target, $this->t('Заполните значение показателя или очистите строку.'));
        }
        if ($label === '') {
          $target = $form['hero']['meta'][$index]['label'] ?? $form['hero']['meta'];
          $form_state->setError($target, $this->t('Заполните подпись показателя или очистите строку.'));
        }
      }
    }
  }

  /**
   * Проверяет поля блока фич.
   */
  private function validateFeatures(array &$form, FormStateInterface $form_state): void {
    $block = $form_state->getValue('features');
    if (!is_array($block)) {
      return;
    }
    $enabled = !empty($block['enabled']);

    if ($enabled && trim((string) ($block['title'] ?? '')) === '') {
      $form_state->setError($form['features']['title'], $this->t('Укажите заголовок блока или отключите его.'));
    }

    $hasItem = FALSE;
    $rows = $block['items'] ?? [];
    if (is_array($rows)) {
      foreach ($rows as $index => $row) {
        if (!is_array($row)) {
          continue;
        }
        $title = trim((string) ($row['title'] ?? ''));
        $text = trim((string) ($row['text'] ?? ''));
        $label = trim((string) ($row['link_label'] ?? ''));
        $url = trim((string) ($row['link_url'] ?? ''));
        if ($title === '' && $text === '' && $label === '' && $url === '') {
          continue;
        }
        $hasItem = TRUE;

        if ($title === '') {
          $target = $form['features']['items'][$index]['title'] ?? $form['features']['items'];
          $form_state->setError($target, $this->t('Укажите заголовок карточки или очистите строку.'));
        }
        if ($label === '' && $url === '') {
          continue;
        }
        if ($label === '') {
          $target = $form['features']['items'][$index]['link_label'] ?? $form['features']['items'];
          $form_state->setError($target, $this->t('Укажите подпись ссылки или очистите ссылку.'));
        }
        if ($url === '') {
          $target = $form['features']['items'][$index]['link_url'] ?? $form['features']['items'];
          $form_state->setError($target, $this->t('Укажите ссылку или очистите подпись.'));
        }
        else {
          $target = $form['features']['items'][$index]['link_url'] ?? $form['features']['items'];
          $this->checkLink($target, $url, $form_state);
        }
      }
    }

    if ($enabled && !$hasItem) {
      $form_state->setError($form['features']['items'], $this->t('Добавьте хотя бы одну карточку или отключите блок.'));
    }
  }

  /**
   * Проверяет поля квиз-баннера.
   */
  private function validateQuiz(array &$form, FormStateInterface $form_state): void {
    $block = $form_state->getValue('quiz');
    if (!is_array($block)) {
      return;
    }
    $enabled = !empty($block['enabled']);
    $title = trim((string) ($block['title'] ?? ''));
    $label = trim((string) ($block['button_label'] ?? ''));
    $url = trim((string) ($block['url'] ?? ''));

    if ($enabled && $title === '') {
      $form_state->setError($form['quiz']['title'], $this->t('Укажите заголовок квиз-баннера или отключите блок.'));
    }
    if ($url !== '') {
      $this->checkLink($form['quiz']['url'], $url, $form_state);
    }
    if ($enabled && $url === '') {
      $form_state->setError($form['quiz']['url'], $this->t('Укажите ссылку на квиз или отключите блок.'));
    }
    if ($enabled && $label === '') {
      $form_state->setError($form['quiz']['button_label'], $this->t('Укажите подпись кнопки или отключите блок.'));
    }
  }

  /**
   * Проверяет поля блока сообщества.
   */
  private function validateCommunity(array &$form, FormStateInterface $form_state): void {
    $block = $form_state->getValue('community');
    if (!is_array($block)) {
      return;
    }
    $enabled = !empty($block['enabled']);

    if ($enabled && trim((string) ($block['title'] ?? '')) === '') {
      $form_state->setError($form['community']['title'], $this->t('Укажите заголовок блока или отключите его.'));
    }

    $forumUrl = trim((string) ($block['forum_url'] ?? ''));
    if ($forumUrl !== '') {
      $this->checkLink($form['community']['forum_url'], $forumUrl, $form_state);
    }

    $topicsRaw = $block['topics_count'] ?? '';
    $topicsRaw = is_scalar($topicsRaw) ? trim((string) $topicsRaw) : '';
    if ($topicsRaw === '') {
      if ($enabled) {
        $form_state->setError($form['community']['topics_count'], $this->t('Укажите число тем от 1 до 10.'));
      }
    }
    elseif (!preg_match('/^\d+$/', $topicsRaw) || (int) $topicsRaw < 1 || (int) $topicsRaw > 10) {
      $form_state->setError($form['community']['topics_count'], $this->t('Число тем должно быть целым от 1 до 10.'));
    }

    $nidRaw = $block['contest_nid'] ?? '';
    $nidRaw = is_scalar($nidRaw) ? trim((string) $nidRaw) : '';
    if ($nidRaw !== '') {
      if (!preg_match('/^\d+$/', $nidRaw)) {
        $form_state->setError($form['community']['contest_nid'], $this->t('ID конкурса должен быть целым неотрицательным числом.'));
      }
      elseif ((int) $nidRaw > 0) {
        $this->validatePinnedContest($form['community']['contest_nid'], (int) $nidRaw, $form_state);
      }
    }
  }

  /**
   * Проверяет, что закреплённый конкурс существует и опубликован.
   */
  private function validatePinnedContest(array &$element, int $nid, FormStateInterface $form_state): void {
    try {
      $node = $this->entityTypeManager->getStorage('node')->load($nid);
    }
    catch (\Throwable) {
      $node = NULL;
    }
    if (!$node instanceof NodeInterface || $node->bundle() !== 'contest') {
      $form_state->setError($element, $this->t('Узел с ID @nid не найден или не является конкурсом.', ['@nid' => $nid]));
      return;
    }
    if (!$node->isPublished()) {
      $form_state->setError($element, $this->t('Конкурс «@title» не опубликован. Опубликуйте его или оставьте 0 для автоподбора.', ['@title' => $node->label()]));
      return;
    }
    $status = $node->hasField('field_contest_status') ? (string) $node->get('field_contest_status')->value : '';
    if ($status !== 'priem') {
      $form_state->setError($element, $this->t('Конкурс «@title» не в статусе «Приём работ». Выберите активный конкурс или оставьте 0 для автоподбора.', ['@title' => $node->label()]));
    }
  }

  /**
   * Проверяет ссылку из настройки.
   */
  private function checkLink(array &$element, string $value, FormStateInterface $form_state): void {
    $reason = $this->invalidLinkReason($value);
    if ($reason !== NULL) {
      $form_state->setError($element, $reason);
    }
  }

  /**
   * Возвращает причину, по которой ссылка не подходит, либо NULL.
   */
  private function invalidLinkReason(string $value): ?TranslatableMarkup {
    $value = trim($value);
    if ($value === '') {
      return NULL;
    }
    if (str_starts_with($value, '#')) {
      return $this->t('Якоря (#) не используем: укажите внутренний путь или полный URL.');
    }
    if (str_starts_with($value, '//')) {
      return $this->t('Укажите внутренний путь с «/» или полный URL с https://.');
    }
    if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $value)) {
      if (!preg_match('#^(https?|mailto|tel):#i', $value)) {
        return $this->t('Недопустимая схема ссылки. Используйте http(s), mailto или tel.');
      }
      try {
        Url::fromUri($value);
      }
      catch (\Throwable) {
        return $this->t('Ссылка выглядит некорректной.');
      }
      return NULL;
    }
    try {
      Url::fromUserInput('/' . ltrim($value, '/'));
    }
    catch (\Throwable) {
      return $this->t('Ссылка выглядит некорректной. Укажите путь (/shop) или полный URL.');
    }
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $existing = $this->config('astro_home.settings')->get('blocks');
    $existing = is_array($existing) ? $existing : [];

    $blocks = [
      'hero' => $this->submitHero($form_state, $this->blockConfig($existing, 'hero')),
      'features' => $this->submitFeatures($form_state),
      'quiz' => $this->submitQuiz($form_state),
      'community' => $this->submitCommunity($form_state),
    ];

    $this->config('astro_home.settings')
      ->set('blocks', $blocks)
      ->save();

    $this->messenger()->addStatus($this->t('Настройки главной страницы сохранены.'));
    $form_state->setRedirect('astro_home.settings');
  }

  /**
   * Собирает значения hero для сохранения.
   */
  private function submitHero(FormStateInterface $form_state, array $existing): array {
    $meta = [];
    $rows = $form_state->getValue(['hero', 'meta']);
    if (is_array($rows)) {
      foreach ($rows as $row) {
        if (!is_array($row)) {
          continue;
        }
        $value = trim((string) ($row['value'] ?? ''));
        $label = trim((string) ($row['label'] ?? ''));
        if ($value === '' && $label === '') {
          continue;
        }
        $meta[] = ['value' => $value, 'label' => $label];
      }
    }

    return [
      'enabled' => (bool) $form_state->getValue(['hero', 'enabled']),
      'weight' => (int) ($form_state->getValue(['hero', 'weight']) ?? 0),
      'date_start' => $this->stringValue($form_state, ['hero', 'date_start']),
      'date_end' => $this->stringValue($form_state, ['hero', 'date_end']),
      'eyebrow' => $this->stringValue($form_state, ['hero', 'eyebrow']),
      'title' => $this->stringValue($form_state, ['hero', 'title']),
      'subtitle' => $this->stringValue($form_state, ['hero', 'subtitle']),
      'text' => $this->stringValue($form_state, ['hero', 'text']),
      'primary_label' => $this->stringValue($form_state, ['hero', 'primary_label']),
      'primary_url' => $this->stringValue($form_state, ['hero', 'primary_url']),
      'secondary_label' => $this->stringValue($form_state, ['hero', 'secondary_label']),
      'secondary_url' => $this->stringValue($form_state, ['hero', 'secondary_url']),
      'meta' => array_slice($meta, 0, self::HERO_META),
      'image_1' => $this->saveImage($form_state->getValue(['hero', 'image_1']), (int) ($existing['image_1'] ?? 0)),
      'image_2' => $this->saveImage($form_state->getValue(['hero', 'image_2']), (int) ($existing['image_2'] ?? 0)),
    ];
  }

  /**
   * Собирает значения блока фич для сохранения.
   */
  private function submitFeatures(FormStateInterface $form_state): array {
    $items = [];
    $rows = $form_state->getValue(['features', 'items']);
    if (is_array($rows)) {
      foreach ($rows as $row) {
        if (!is_array($row)) {
          continue;
        }
        $title = trim((string) ($row['title'] ?? ''));
        $text = trim((string) ($row['text'] ?? ''));
        $label = trim((string) ($row['link_label'] ?? ''));
        $url = trim((string) ($row['link_url'] ?? ''));
        if ($title === '' && $text === '' && $label === '' && $url === '') {
          continue;
        }
        $items[] = [
          'title' => $title,
          'text' => $text,
          'link_label' => $label,
          'link_url' => $url,
        ];
      }
    }

    return [
      'enabled' => (bool) $form_state->getValue(['features', 'enabled']),
      'weight' => (int) ($form_state->getValue(['features', 'weight']) ?? self::BLOCK_DEFAULTS['features']),
      'date_start' => $this->stringValue($form_state, ['features', 'date_start']),
      'date_end' => $this->stringValue($form_state, ['features', 'date_end']),
      'eyebrow' => $this->stringValue($form_state, ['features', 'eyebrow']),
      'title' => $this->stringValue($form_state, ['features', 'title']),
      'text' => $this->stringValue($form_state, ['features', 'text']),
      'items' => $items,
    ];
  }

  /**
   * Собирает значения квиз-баннера для сохранения.
   */
  private function submitQuiz(FormStateInterface $form_state): array {
    return [
      'enabled' => (bool) $form_state->getValue(['quiz', 'enabled']),
      'weight' => (int) ($form_state->getValue(['quiz', 'weight']) ?? self::BLOCK_DEFAULTS['quiz']),
      'date_start' => $this->stringValue($form_state, ['quiz', 'date_start']),
      'date_end' => $this->stringValue($form_state, ['quiz', 'date_end']),
      'eyebrow' => $this->stringValue($form_state, ['quiz', 'eyebrow']),
      'title' => $this->stringValue($form_state, ['quiz', 'title']),
      'text' => $this->stringValue($form_state, ['quiz', 'text']),
      'button_label' => $this->stringValue($form_state, ['quiz', 'button_label']),
      'url' => $this->stringValue($form_state, ['quiz', 'url']),
    ];
  }

  /**
   * Собирает значения блока сообщества для сохранения.
   */
  private function submitCommunity(FormStateInterface $form_state): array {
    $topicsRaw = $this->stringValue($form_state, ['community', 'topics_count']);
    $topicsCount = $topicsRaw === '' ? 4 : (int) $topicsRaw;
    $topicsCount = max(1, min(10, $topicsCount));

    return [
      'enabled' => (bool) $form_state->getValue(['community', 'enabled']),
      'weight' => (int) ($form_state->getValue(['community', 'weight']) ?? self::BLOCK_DEFAULTS['community']),
      'date_start' => $this->stringValue($form_state, ['community', 'date_start']),
      'date_end' => $this->stringValue($form_state, ['community', 'date_end']),
      'eyebrow' => $this->stringValue($form_state, ['community', 'eyebrow']),
      'title' => $this->stringValue($form_state, ['community', 'title']),
      'text' => $this->stringValue($form_state, ['community', 'text']),
      'forum_url' => $this->stringValue($form_state, ['community', 'forum_url']),
      'topics_count' => $topicsCount,
      'contest_nid' => max(0, (int) $this->stringValue($form_state, ['community', 'contest_nid'])),
      'contest_label' => $this->stringValue($form_state, ['community', 'contest_label']),
      'contest_button_label' => $this->stringValue($form_state, ['community', 'contest_button_label']),
    ];
  }

  /**
   * Сохраняет обложку: помечает файл постоянным и ведёт учёт использования.
   *
   * При замене или удалении старого файла его использование снимается, сам
   * файл не удаляется (его может использовать другой материал).
   */
  private function saveImage(mixed $value, int $oldFid): int {
    $newFid = 0;
    if (is_array($value)) {
      $first = reset($value);
      if ($first !== FALSE) {
        $newFid = (int) $first;
      }
    }
    elseif (is_scalar($value)) {
      $newFid = (int) $value;
    }

    if ($newFid === $oldFid) {
      return $newFid;
    }

    try {
      $storage = $this->entityTypeManager->getStorage('file');
      if ($newFid > 0) {
        $file = $storage->load($newFid);
        if ($file instanceof FileInterface) {
          if (!$file->isPermanent()) {
            $file->setPermanent();
            $file->save();
          }
          $this->fileUsage->add($file, 'astro_home', 'config', 'astro_home.settings');
        }
        else {
          $newFid = 0;
        }
      }
      if ($oldFid > 0 && $oldFid !== $newFid) {
        $oldFile = $storage->load($oldFid);
        if ($oldFile instanceof FileInterface) {
          $this->fileUsage->delete($oldFile, 'astro_home', 'config', 'astro_home.settings');
        }
      }
    }
    catch (\Throwable) {
      // Не сохраняем битую ссылку на файл: остаётся прежняя обложка.
      return $oldFid;
    }

    return $newFid;
  }

  /**
   * Значение настройки из формы как обрезанная строка.
   */
  private function stringValue(FormStateInterface $form_state, array $parents): string {
    $value = $form_state->getValue($parents);
    return is_scalar($value) ? trim((string) $value) : '';
  }

  /**
   * Настройки блока из конфига (пустой массив, если блока нет).
   */
  private function blockConfig(array $blocks, string $key): array {
    $value = $blocks[$key] ?? NULL;
    return is_array($value) ? $value : [];
  }

  /**
   * Ровно $count строк из массива настроек (недостающие - пустые).
   */
  private function rows(mixed $rows, int $count): array {
    $rows = is_array($rows) ? array_values($rows) : [];
    $result = [];
    for ($i = 0; $i < $count; $i++) {
      $result[$i] = is_array($rows[$i] ?? NULL) ? $rows[$i] : [];
    }
    return $result;
  }

  /**
   * Значение настройки как обрезанная строка.
   */
  private function text(mixed $value): string {
    return is_scalar($value) ? trim((string) $value) : '';
  }

  /**
   * Проверяет дату в формате Y-m-d.
   */
  private function isValidDate(string $value): bool {
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $matches)) {
      return FALSE;
    }
    return checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1]);
  }

}
