<?php

declare(strict_types=1);

namespace Drupal\astro_home;

use Drupal\comment\CommentStatisticsInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Utility\Unicode;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Datetime\DrupalDateTime;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\file\FileInterface;
use Drupal\node\NodeInterface;

/**
 * Собирает данные для главной страницы из astro_home.settings и контента.
 *
 * Шаблон не запрашивает сущности и не разбирает конфиг: сюда приходят готовые
 * блоки в порядке weight, только включённые и попавшие в диапазон дат.
 * Ссылки строятся через Url::fromUserInput()/Url::fromRoute() и потому
 * учитывают base path (/tf/). Данные, которых нет, остаются пустыми: шаблон
 * показывает честное пустое состояние вместо демо-контента.
 */
final class HomeBuilder {

  /**
   * Машинные имена блоков в порядке, принятом для равных весов.
   */
  private const BLOCK_KEYS = ['hero', 'features', 'quiz', 'community'];

  /**
   * Тексты интерфейса главной, которых нет в схеме настроек 5.1.
   *
   * Источник: STAGE4_CONTENT.md, раздел 2 (home.ui). В конфиг не выносятся:
   * схема astro_home.settings описывает только blocks.
   */
  private const UI = [
    'topics_title' => 'Сейчас обсуждают',
    'forum_link' => 'Все темы →',
    'contest_text_fallback' => 'Придумай дом, в котором хочется жить в 2252 году: астероид, лунную базу или целую планету. Рассказы, рисунки и комиксы уже принимаются.',
    'contest_deadline_prefix' => 'Приём работ до',
    'contest_deadline_pending' => 'Сроки приёма уточняются',
    'forum_empty_title' => 'Пока на форуме тихо',
    'forum_empty_text' => 'Здесь появятся свежие темы. Начните разговор первым: расскажите, с какой книги вы начали или какую технологию из 2252 года хотели бы увидеть уже сегодня.',
    'forum_empty_action' => 'Начать разговор',
    'contest_empty_title' => 'Сейчас конкурс не проводится',
    'contest_empty_text' => 'Мы готовим новый конкурс. Пока можно посмотреть работы и итоги прошлых сезонов - там есть на что вдохновиться.',
    'contest_empty_action' => 'Смотреть архив конкурсов',
    'both_empty_title' => 'Пока на станции тихо',
    'both_empty_text' => 'Здесь появятся свежие темы форума и анонс конкурса. Начните разговор первым или загляните в архив конкурсов - там уже есть работы, которые стоит увидеть.',
    'both_empty_primary' => 'Начать разговор',
    'both_empty_secondary' => 'Смотреть архив конкурсов',
  ];

  /**
   * Запасные обложки книг из ассетов модуля: файл, alt, размеры.
   */
  private const ASSET_COVERS = [
    [
      'file' => 'book1.webp',
      'alt' => 'Обложка книги «Астровитянка. Космический Маугли»',
      'width' => 600,
      'height' => 744,
    ],
    [
      'file' => 'book2.webp',
      'alt' => 'Обложка книги «Астровитянка. Теория катастрофы»',
      'width' => 600,
      'height' => 744,
    ],
  ];

  /**
   * Конструктор.
   */
  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly TimeInterface $time,
    private readonly FileUrlGeneratorInterface $fileUrlGenerator,
    private readonly CommentStatisticsInterface $commentStatistics,
    private readonly AccountInterface $currentUser,
    private readonly ModuleExtensionList $moduleExtensionList,
  ) {}

  /**
   * Возвращает блоки главной в порядке вывода и метаданные кэша.
   *
   * @return array{
   *   blocks: array<int, array{type: string, data: array}>,
   *   cache_contexts: string[],
   *   cache_tags: string[]
   * }
   *   Блоки для шаблона и контексты/теги, собранные при генерации ссылок.
   */
  public function build(): array {
    $configured = $this->configFactory->get('astro_home.settings')->get('blocks');
    $configured = is_array($configured) ? $configured : [];
    $today = $this->today();

    $weighted = [];
    foreach (self::BLOCK_KEYS as $key) {
      $blockConfig = $configured[$key] ?? NULL;
      if (!is_array($blockConfig) || empty($blockConfig['enabled'])) {
        continue;
      }
      if (!$this->isPublished($blockConfig, $today)) {
        continue;
      }
      $weighted[] = [
        'key' => $key,
        'weight' => (int) ($blockConfig['weight'] ?? 0),
        'config' => $blockConfig,
      ];
    }

    $order = array_flip(self::BLOCK_KEYS);
    usort($weighted, static fn (array $a, array $b): int => [$a['weight'], $order[$a['key']]] <=> [$b['weight'], $order[$b['key']]]);

    $metadata = new CacheableMetadata();
    $blocks = [];
    foreach ($weighted as $entry) {
      $data = match ($entry['key']) {
        'hero' => $this->buildHero($entry['config'], $metadata),
        'features' => $this->buildFeatures($entry['config'], $metadata),
        'quiz' => $this->buildQuiz($entry['config'], $metadata),
        'community' => $this->buildCommunity($entry['config'], $metadata),
        default => [],
      };
      if ($data !== []) {
        $blocks[] = [
          'type' => $entry['key'],
          'data' => $data,
        ];
      }
    }

    return [
      'blocks' => $blocks,
      'cache_contexts' => $metadata->getCacheContexts(),
      'cache_tags' => $metadata->getCacheTags(),
    ];
  }

  /**
   * Сегодняшняя дата сайта в формате Y-m-d.
   */
  private function today(): string {
    return $this->formatSiteDate($this->time->getCurrentTime(), 'Y-m-d');
  }

  /**
   * Часовой пояс сайта (system.date timezone.default).
   */
  private function siteTimezone(): \DateTimeZone {
    $timezoneName = $this->configFactory->get('system.date')->get('timezone.default');
    $timezoneName = is_string($timezoneName) && $timezoneName !== '' ? $timezoneName : 'UTC';
    try {
      return new \DateTimeZone($timezoneName);
    }
    catch (\Exception) {
      return new \DateTimeZone('UTC');
    }
  }

  /**
   * Форматирует timestamp в дату сайта по PHP-шаблону.
   */
  private function formatSiteDate(int $timestamp, string $format): string {
    return (new \DateTimeImmutable('@' . $timestamp))
      ->setTimezone($this->siteTimezone())
      ->format($format);
  }

  /**
   * Длинная дата по-русски: «10 февраля 2027».
   *
   * Месяцы заданы списком, чтобы не зависеть от загруженных переводов дат.
   */
  private function formatRussianLongDate(int $timestamp): string {
    $date = (new \DateTimeImmutable('@' . $timestamp))->setTimezone($this->siteTimezone());
    $months = [
      1 => 'января',
      2 => 'февраля',
      3 => 'марта',
      4 => 'апреля',
      5 => 'мая',
      6 => 'июня',
      7 => 'июля',
      8 => 'августа',
      9 => 'сентября',
      10 => 'октября',
      11 => 'ноября',
      12 => 'декабря',
    ];
    $month = (int) $date->format('n');
    return $date->format('j') . ' ' . ($months[$month] ?? $date->format('F')) . ' ' . $date->format('Y');
  }

  /**
   * Попадает ли блок в диапазон дат публикации.
   *
   * Пустая дата - без ограничения; некорректная строка игнорируется, чтобы
   * опечатка в конфиге не скрывала блок навсегда.
   */
  private function isPublished(array $config, string $today): bool {
    $start = $this->text($config['date_start'] ?? '');
    $end = $this->text($config['date_end'] ?? '');
    if ($start !== '' && $this->isValidDate($start) && $today < $start) {
      return FALSE;
    }
    if ($end !== '' && $this->isValidDate($end) && $today > $end) {
      return FALSE;
    }
    return TRUE;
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

  /**
   * Собирает hero.
   *
   * @return array
   *   Данные блока либо пустой массив, если показывать нечего.
   */
  private function buildHero(array $config, CacheableMetadata $metadata): array {
    $title = $this->text($config['title'] ?? '');
    $eyebrow = $this->text($config['eyebrow'] ?? '');
    $subtitle = $this->text($config['subtitle'] ?? '');
    $text = $this->text($config['text'] ?? '');
    $primary = $this->cta($config['primary_label'] ?? '', $config['primary_url'] ?? '', $metadata);
    $secondary = $this->cta($config['secondary_label'] ?? '', $config['secondary_url'] ?? '', $metadata);

    $meta = [];
    $rawMeta = $config['meta'] ?? [];
    if (is_array($rawMeta)) {
      foreach ($rawMeta as $row) {
        if (!is_array($row)) {
          continue;
        }
        $value = $this->text($row['value'] ?? '');
        $label = $this->text($row['label'] ?? '');
        if ($value === '' && $label === '') {
          continue;
        }
        $meta[] = ['value' => $value, 'label' => $label];
        if (count($meta) === 3) {
          break;
        }
      }
    }

    $images = $this->heroImages($config, $title, $metadata);

    if ($title === '' && $eyebrow === '' && $subtitle === '' && $text === '' && $primary === NULL && $secondary === NULL && $meta === [] && $images === []) {
      return [];
    }

    return [
      'eyebrow' => $eyebrow,
      'title' => $title,
      'subtitle' => $subtitle,
      'text' => $text,
      'primary' => $primary,
      'secondary' => $secondary,
      'meta' => $meta,
      'images' => $images,
    ];
  }

  /**
   * Собирает кнопку: обе части должны быть заполнены, ссылка - валидной.
   *
   * @return array{label: string, url: string}|null
   *   Кнопка либо NULL.
   */
  private function cta(mixed $label, mixed $url, CacheableMetadata $metadata): ?array {
    $label = $this->text($label);
    $url = $this->text($url);
    if ($label === '' || $url === '') {
      return NULL;
    }
    $resolved = $this->resolveUrl($url, $metadata);
    return $resolved === NULL ? NULL : ['label' => $label, 'url' => $resolved];
  }

  /**
   * Обложки hero: загруженные, затем обложки книг, затем ассеты модуля.
   *
   * @return array<int, array{src: string, alt: string, width: int|null, height: int|null}>
   *   До двух изображений.
   */
  private function heroImages(array $config, string $title, CacheableMetadata $metadata): array {
    $uploaded = [];
    $uploaded[1] = $this->uploadedImage((int) ($config['image_1'] ?? 0), $title);
    $uploaded[2] = $this->uploadedImage((int) ($config['image_2'] ?? 0), $title);

    if ($uploaded[1] !== NULL && $uploaded[2] !== NULL) {
      return [$uploaded[1], $uploaded[2]];
    }

    $fallback = array_merge($this->bookCoverImages($metadata), $this->assetCoverImages());
    $images = [];
    foreach ([1, 2] as $slot) {
      if ($uploaded[$slot] !== NULL) {
        $images[] = $uploaded[$slot];
      }
      elseif ($fallback !== []) {
        $images[] = array_shift($fallback);
      }
    }
    return $images;
  }

  /**
   * Загруженная в настройках обложка (managed_file).
   *
   * @return array{src: string, alt: string, width: int|null, height: int|null}|null
   *   Изображение либо NULL, если файла нет.
   */
  private function uploadedImage(int $fid, string $title): ?array {
    if ($fid <= 0) {
      return NULL;
    }
    try {
      $file = $this->entityTypeManager->getStorage('file')->load($fid);
    }
    catch (\Throwable) {
      return NULL;
    }
    if (!$file instanceof FileInterface) {
      return NULL;
    }
    $uri = $file->getFileUri();
    try {
      if (!file_exists($uri)) {
        return NULL;
      }
      $src = $this->fileUrlGenerator->generateString($uri);
    }
    catch (\Throwable) {
      return NULL;
    }
    if ($src === '') {
      return NULL;
    }
    $alt = $title !== '' ? 'Обложка книги «' . $title . '»' : 'Обложка книги';
    return [
      'src' => $src,
      'alt' => $alt,
      'width' => NULL,
      'height' => NULL,
    ];
  }

  /**
   * Обложки двух первых опубликованных книг.
   *
   * @return array<int, array{src: string, alt: string, width: int|null, height: int|null}>
   *   Изображения книг (не больше двух).
   */
  private function bookCoverImages(CacheableMetadata $metadata): array {
    $metadata->addCacheContexts(['user.permissions', 'user.node_grants:view']);
    try {
      $storage = $this->entityTypeManager->getStorage('node');
      $nids = $storage->getQuery()
        ->accessCheck(TRUE)
        ->condition('type', 'book')
        ->condition('status', 1)
        ->sort('created', 'ASC')
        ->sort('nid', 'ASC')
        ->range(0, 2)
        ->execute();
      if (!$nids) {
        return [];
      }
      $nodes = $storage->loadMultiple($nids);
    }
    catch (\Throwable) {
      return [];
    }

    $images = [];
    foreach ($nids as $nid) {
      $node = $nodes[$nid] ?? NULL;
      if (!$node instanceof NodeInterface || $node->bundle() !== 'book' || !$node->isPublished()) {
        continue;
      }
      if (!$node->hasField('field_cover') || $node->get('field_cover')->isEmpty()) {
        continue;
      }
      $item = $node->get('field_cover')->first();
      if ($item === NULL) {
        continue;
      }
      $file = $item->entity ?? NULL;
      if (!$file instanceof FileInterface) {
        continue;
      }
      try {
        if (!file_exists($file->getFileUri())) {
          continue;
        }
        $src = $this->fileUrlGenerator->generateString($file->getFileUri());
      }
      catch (\Throwable) {
        continue;
      }
      if ($src === '') {
        continue;
      }
      $alt = $this->text($item->alt ?? '');
      if ($alt === '') {
        $alt = 'Обложка книги «' . $node->label() . '»';
      }
      $width = (int) ($item->width ?? 0);
      $height = (int) ($item->height ?? 0);
      $images[] = [
        'src' => $src,
        'alt' => $alt,
        'width' => $width > 0 ? $width : NULL,
        'height' => $height > 0 ? $height : NULL,
      ];
      if (count($images) === 2) {
        break;
      }
    }
    return $images;
  }

  /**
   * Запасные обложки из ассетов модуля (если книг с обложками нет).
   *
   * @return array<int, array{src: string, alt: string, width: int|null, height: int|null}>
   *   Изображения из assets/books.
   */
  private function assetCoverImages(): array {
    try {
      $modulePath = $this->moduleExtensionList->getPath('astro_home');
    }
    catch (\Throwable) {
      return [];
    }
    $images = [];
    foreach (self::ASSET_COVERS as $cover) {
      $relative = $modulePath . '/assets/books/' . $cover['file'];
      if (!is_file(DRUPAL_ROOT . '/' . $relative)) {
        continue;
      }
      $images[] = [
        'src' => base_path() . $relative,
        'alt' => $cover['alt'],
        'width' => $cover['width'],
        'height' => $cover['height'],
      ];
    }
    return $images;
  }

  /**
   * Собирает блок «Войди во вселенную».
   *
   * @return array
   *   Данные блока либо пустой массив, если карточек нет.
   */
  private function buildFeatures(array $config, CacheableMetadata $metadata): array {
    $eyebrow = $this->text($config['eyebrow'] ?? '');
    $title = $this->text($config['title'] ?? '');
    $text = $this->text($config['text'] ?? '');

    $items = [];
    $rawItems = $config['items'] ?? [];
    if (is_array($rawItems)) {
      foreach ($rawItems as $item) {
        if (!is_array($item)) {
          continue;
        }
        $itemTitle = $this->text($item['title'] ?? '');
        $itemText = $this->text($item['text'] ?? '');
        $link = $this->featureLink(
          $this->text($item['link_label'] ?? ''),
          $this->text($item['link_url'] ?? ''),
          $metadata,
        );
        if ($itemTitle === '' && $itemText === '' && $link === NULL) {
          continue;
        }
        $items[] = [
          'title' => $itemTitle,
          'text' => $itemText,
          'link' => $link,
        ];
      }
    }

    if ($items === []) {
      return [];
    }

    return [
      'eyebrow' => $eyebrow,
      'title' => $title,
      'text' => $text,
      'items' => $items,
    ];
  }

  /**
   * Ссылка карточки; для карточки паспорта учитывает вход на сайт.
   *
   * @return array{label: string, url: string}|null
   *   Ссылка либо NULL.
   */
  private function featureLink(string $label, string $url, CacheableMetadata $metadata): ?array {
    if ($label === '' || $url === '') {
      return NULL;
    }
    if ($this->isUserPath($url)) {
      // Гостю «Мой паспорт» ведёт на вход; после входа - на профиль.
      // Ссылка зависит только от факта входа, поэтому контекст - роль
      // authenticated, а не весь пользовательский контекст.
      $metadata->addCacheContexts(['user.roles:authenticated']);
      if (!$this->currentUser->isAuthenticated()) {
        $url = '/user/login';
      }
    }
    $resolved = $this->resolveUrl($url, $metadata);
    return $resolved === NULL ? NULL : ['label' => $label, 'url' => $resolved];
  }

  /**
   * Ведёт ли ссылка на /user (профиль/паспорт).
   */
  private function isUserPath(string $url): bool {
    $url = trim($url);
    if ($url === '' || str_starts_with($url, '//') || preg_match('#^[a-z][a-z0-9+.-]*:#i', $url)) {
      return FALSE;
    }
    $path = '/' . ltrim($url, '/');
    $path = (string) preg_replace('/[?#].*$/', '', $path);
    return $path === '/user' || $path === '/user/';
  }

  /**
   * Собирает квиз-баннер.
   *
   * @return array
   *   Данные блока либо пустой массив, если показывать нечего.
   */
  private function buildQuiz(array $config, CacheableMetadata $metadata): array {
    $eyebrow = $this->text($config['eyebrow'] ?? '');
    $title = $this->text($config['title'] ?? '');
    $text = $this->text($config['text'] ?? '');
    $button = $this->cta($config['button_label'] ?? '', $config['url'] ?? '', $metadata);

    if ($eyebrow === '' && $title === '' && $text === '' && $button === NULL) {
      return [];
    }

    return [
      'eyebrow' => $eyebrow,
      'title' => $title,
      'text' => $text,
      'button' => $button,
    ];
  }

  /**
   * Собирает блок «Что происходит на станции».
   *
   * @return array
   *   Данные блока, включая режим раскладки и пустые состояния.
   */
  private function buildCommunity(array $config, CacheableMetadata $metadata): array {
    $eyebrow = $this->text($config['eyebrow'] ?? '');
    $title = $this->text($config['title'] ?? '');
    $text = $this->text($config['text'] ?? '');

    $forumUrl = $this->resolveUrl($this->text($config['forum_url'] ?? ''), $metadata);
    $contestsUrl = $this->resolveUrl('/contests', $metadata);

    $topicsLimit = (int) ($config['topics_count'] ?? 4);
    $topicsLimit = max(1, min(10, $topicsLimit));
    $topics = $this->loadForumTopics($topicsLimit, $metadata);

    $contestNode = $this->findContest((int) ($config['contest_nid'] ?? 0), $metadata);
    $contest = $contestNode !== NULL ? $this->buildContestCard($contestNode, $config, $metadata) : NULL;

    $hasTopics = $topics !== [];
    $hasContest = $contest !== NULL;
    if ($hasTopics && $hasContest) {
      $mode = 'both';
    }
    elseif ($hasTopics) {
      $mode = 'no_contest';
    }
    elseif ($hasContest) {
      $mode = 'no_topics';
    }
    else {
      $mode = 'empty';
    }

    // Для пустого форума ссылка на /forum нужна даже если forum_url очистили:
    // иначе из пустого состояния некуда уйти.
    $forumEmptyUrl = $forumUrl ?? $this->resolveUrl('/forum', $metadata);

    $forumEmpty = [
      'title' => self::UI['forum_empty_title'],
      'text' => self::UI['forum_empty_text'],
      'action' => $forumEmptyUrl !== NULL ? [
        'label' => self::UI['forum_empty_action'],
        'url' => $forumEmptyUrl,
      ] : NULL,
    ];
    $contestEmpty = [
      'title' => self::UI['contest_empty_title'],
      'text' => self::UI['contest_empty_text'],
      'action' => $contestsUrl !== NULL ? [
        'label' => self::UI['contest_empty_action'],
        'url' => $contestsUrl,
      ] : NULL,
    ];
    $emptyBoth = [
      'title' => self::UI['both_empty_title'],
      'text' => self::UI['both_empty_text'],
      'primary' => $forumEmptyUrl !== NULL ? [
        'label' => self::UI['both_empty_primary'],
        'url' => $forumEmptyUrl,
      ] : NULL,
      'secondary' => $contestsUrl !== NULL ? [
        'label' => self::UI['both_empty_secondary'],
        'url' => $contestsUrl,
      ] : NULL,
    ];

    return [
      'eyebrow' => $eyebrow,
      'title' => $title,
      'text' => $text,
      'mode' => $mode,
      'topics_title' => self::UI['topics_title'],
      'topics' => $topics,
      'forum' => $forumUrl !== NULL ? [
        'label' => self::UI['forum_link'],
        'url' => $forumUrl,
      ] : NULL,
      'contest' => $contest,
      'empty_forum' => $forumEmpty,
      'empty_contest' => $contestEmpty,
      'empty_both' => $emptyBoth,
    ];
  }

  /**
   * Загружает последние опубликованные темы форума.
   *
   * @return array<int, array<string, mixed>>
   *   Темы: номер, заголовок, ссылка, категория, ответы, время.
   */
  private function loadForumTopics(int $limit, CacheableMetadata $metadata): array {
    // Выборка идёт с проверкой доступа: учитываем права и гранты узлов.
    $metadata->addCacheContexts(['user.permissions', 'user.node_grants:view']);
    try {
      $storage = $this->entityTypeManager->getStorage('node');
      $nids = $storage->getQuery()
        ->accessCheck(TRUE)
        ->condition('type', 'forum_topic')
        ->condition('status', 1)
        ->sort('created', 'DESC')
        ->sort('nid', 'DESC')
        ->range(0, $limit)
        ->execute();
      if (!$nids) {
        return [];
      }
      $loaded = $storage->loadMultiple($nids);
    }
    catch (\Throwable) {
      return [];
    }

    // Сохраняем порядок выборки (свежие сверху), даже если loadMultiple
    // вернул узлы в порядке ключей.
    $nodes = [];
    foreach ($nids as $nid) {
      $node = $loaded[$nid] ?? NULL;
      if ($node instanceof NodeInterface && $node->bundle() === 'forum_topic' && $node->isPublished()) {
        $nodes[(int) $nid] = $node;
      }
    }
    if ($nodes === []) {
      return [];
    }

    $stats = $this->readCommentStats($nodes);
    $now = $this->time->getCurrentTime();
    $topics = [];
    foreach ($nodes as $nid => $node) {
      try {
        $url = $this->generateUrl($node->toUrl(), $metadata);
      }
      catch (\Throwable) {
        $url = NULL;
      }
      if ($url === NULL) {
        continue;
      }

      $category = '';
      if ($node->hasField('field_forum_category') && !$node->get('field_forum_category')->isEmpty()) {
        $term = $node->get('field_forum_category')->entity;
        if ($term !== NULL) {
          $category = $this->text($term->label());
        }
      }

      $stat = $stats[(int) $nid] ?? NULL;
      $replies = $stat !== NULL ? max(0, (int) ($stat->comment_count ?? 0)) : 0;
      $created = (int) $node->getCreatedTime();
      $lastComment = $stat !== NULL ? (int) ($stat->last_comment_timestamp ?? 0) : 0;
      $activity = ($replies > 0 && $lastComment > 0) ? $lastComment : $created;
      if ($activity <= 0) {
        $activity = $now;
      }

      $topics[] = [
        'num' => sprintf('%02d', count($topics) + 1),
        'title' => $node->label(),
        'url' => $url,
        'category' => $category,
        'replies' => $this->repliesLabel($replies),
        'timestamp' => $activity,
        'iso' => gmdate('c', $activity),
        'time' => $this->formatRelative($activity, $now),
      ];
    }
    return $topics;
  }

  /**
   * Читает статистику комментариев (число ответов и время последнего).
   *
   * @param \Drupal\node\NodeInterface[] $nodes
   *   Узлы, ключ - nid.
   *
   * @return array<int, object>
   *   Записи comment_entity_statistics, ключ - nid.
   */
  private function readCommentStats(array $nodes): array {
    try {
      $records = $this->commentStatistics->read($nodes, 'node');
    }
    catch (\Throwable) {
      return [];
    }
    $stats = [];
    foreach ($records as $record) {
      if (!is_object($record)) {
        continue;
      }
      if ((string) ($record->field_name ?? '') !== 'field_forum_comments') {
        continue;
      }
      $nid = (int) ($record->entity_id ?? 0);
      if ($nid > 0) {
        $stats[$nid] = $record;
      }
    }
    return $stats;
  }

  /**
   * Находит активный конкурс.
   *
   * contest_nid = 0: последний опубликованный конкурс со статусом priem.
   * contest_nid > 0: только этот узел, если он опубликован, в статусе priem и
   * доступен; иначе NULL (блок покажет пустое состояние конкурса, без
   * подмены другим конкурсом).
   */
  private function findContest(int $pinnedNid, CacheableMetadata $metadata): ?NodeInterface {
    $metadata->addCacheContexts(['user.permissions', 'user.node_grants:view']);
    try {
      $storage = $this->entityTypeManager->getStorage('node');
    }
    catch (\Throwable) {
      return NULL;
    }

    if ($pinnedNid > 0) {
      try {
        $pinned = $storage->load($pinnedNid);
      }
      catch (\Throwable) {
        $pinned = NULL;
      }
      if ($pinned instanceof NodeInterface && $pinned->bundle() === 'contest' && $pinned->isPublished() && $pinned->access('view')) {
        $status = $pinned->hasField('field_contest_status') ? (string) $pinned->get('field_contest_status')->value : '';
        if ($status === 'priem') {
          return $pinned;
        }
      }
      return NULL;
    }

    try {
      $nids = $storage->getQuery()
        ->accessCheck(TRUE)
        ->condition('type', 'contest')
        ->condition('status', 1)
        ->condition('field_contest_status', 'priem')
        ->sort('created', 'DESC')
        ->sort('nid', 'DESC')
        ->range(0, 1)
        ->execute();
      if (!$nids) {
        return NULL;
      }
      $nodes = $storage->loadMultiple($nids);
    }
    catch (\Throwable) {
      return NULL;
    }
    foreach ($nodes as $node) {
      if ($node instanceof NodeInterface && $node->bundle() === 'contest' && $node->isPublished() && $node->access('view')) {
        return $node;
      }
    }
    return NULL;
  }

  /**
   * Данные карточки активного конкурса.
   *
   * @return array<string, mixed>|null
   *   Карточка либо NULL, если не удалось построить ссылку.
   */
  private function buildContestCard(NodeInterface $node, array $config, CacheableMetadata $metadata): ?array {
    try {
      $url = $this->generateUrl($node->toUrl(), $metadata);
    }
    catch (\Throwable) {
      $url = NULL;
    }
    if ($url === NULL) {
      return NULL;
    }

    $lead = $this->contestLead($node);
    $buttonLabel = $this->text($config['contest_button_label'] ?? '');

    return [
      'eyebrow' => $this->text($config['contest_label'] ?? ''),
      'title' => $this->text($node->label()),
      'url' => $url,
      'text' => $lead !== '' ? $lead : self::UI['contest_text_fallback'],
      'deadline' => $this->contestDeadline($node),
      'button' => $buttonLabel !== '' ? ['label' => $buttonLabel, 'url' => $url] : NULL,
    ];
  }

  /**
   * Лид конкурса: первый абзац field_rules до нумерованных правил.
   *
   * Если в тексте нет описания (только правила), возвращает пустую строку -
   * шаблон возьмёт стартовый текст из настроек контента.
   */
  private function contestLead(NodeInterface $contest): string {
    if (!$contest->hasField('field_rules') || $contest->get('field_rules')->isEmpty()) {
      return '';
    }
    $raw = (string) $contest->get('field_rules')->value;
    if (trim($raw) === '') {
      return '';
    }

    // Отрезаем список правил (<ol>/<ul>), если он идёт после описания.
    $parts = preg_split('/<(?:ol|ul)\b/i', $raw, 2);
    $prefix = is_array($parts) ? $parts[0] : $raw;
    $prefix = (string) preg_replace('/<\/(?:p|div|li|h[1-6]|blockquote|tr)>/i', "\n", $prefix);
    $prefix = (string) preg_replace('/<br\s*\/?>/i', "\n", $prefix);
    $text = html_entity_decode(strip_tags($prefix), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $lines = preg_split('/\R/u', $text);
    if (!is_array($lines)) {
      return '';
    }

    $lead = [];
    foreach ($lines as $line) {
      $line = trim((string) preg_replace('/\s+/u', ' ', $line));
      if ($line === '') {
        continue;
      }
      if (preg_match('/^\d+[.)]\s/u', $line)) {
        break;
      }
      if (preg_match('/^(Правила|Номинации|Призы|Условия|Сроки|Этапы)\b/iu', $line)) {
        break;
      }
      $lead[] = $line;
      if (mb_strlen(implode(' ', $lead)) > 420) {
        break;
      }
    }

    $lead = trim(implode(' ', $lead));
    if (mb_strlen($lead) < 40) {
      return '';
    }
    if (mb_strlen($lead) > 320) {
      $lead = Unicode::truncate($lead, 320, TRUE, TRUE);
    }
    return $lead;
  }

  /**
   * Подпись со сроком приёма работ: дата окончания либо честная заглушка.
   */
  private function contestDeadline(NodeInterface $contest): string {
    if ($contest->hasField('field_deadline') && !$contest->get('field_deadline')->isEmpty()) {
      $item = $contest->get('field_deadline')->first();
      if ($item !== NULL) {
        // field_deadline - диапазон (daterange): берём конец приёма работ.
        $date = $item->end_date ?? NULL;
        if (!$date instanceof DrupalDateTime) {
          $date = $item->start_date ?? NULL;
        }
        if (!$date instanceof DrupalDateTime) {
          $date = $item->date ?? NULL;
        }
        if ($date instanceof DrupalDateTime) {
          return self::UI['contest_deadline_prefix'] . ' ' . $this->formatRussianLongDate($date->getTimestamp());
        }
      }
    }
    return self::UI['contest_deadline_pending'];
  }

  /**
   * Подпись с числом ответов.
   */
  private function repliesLabel(int $count): string {
    if ($count <= 0) {
      return 'Нет ответов';
    }
    return $count . ' ' . $this->plural($count, 'ответ', 'ответа', 'ответов');
  }

  /**
   * Подпись относительного времени («5 минут назад», «вчера»).
   */
  private function formatRelative(int $timestamp, int $now): string {
    $diff = max(0, $now - $timestamp);
    if ($diff < 60) {
      return 'только что';
    }
    if ($diff < 3600) {
      $minutes = intdiv($diff, 60);
      return $minutes . ' ' . $this->plural($minutes, 'минуту', 'минуты', 'минут') . ' назад';
    }
    if ($diff < 86400) {
      $hours = intdiv($diff, 3600);
      return $hours . ' ' . $this->plural($hours, 'час', 'часа', 'часов') . ' назад';
    }
    if ($diff < 172800) {
      return 'вчера';
    }
    if ($diff < 604800) {
      $days = intdiv($diff, 86400);
      return $days . ' ' . $this->plural($days, 'день', 'дня', 'дней') . ' назад';
    }
    return $this->formatSiteDate($timestamp, 'd.m.Y');
  }

  /**
   * Русское склонение существительного при числе.
   */
  private function plural(int $number, string $one, string $few, string $many): string {
    $mod10 = $number % 10;
    $mod100 = $number % 100;
    if ($mod10 === 1 && $mod100 !== 11) {
      return $one;
    }
    if ($mod10 >= 2 && $mod10 <= 4 && ($mod100 < 12 || $mod100 > 14)) {
      return $few;
    }
    return $many;
  }

  /**
   * Разрешает ссылку из настроек в готовый URL.
   *
   * Внутренние пути начинаются с «/» (можно и без него - добавим) и проходят
   * через Url::fromUserInput(), поэтому получают base path (/tf/). Внешние
   * http(s)/mailto/tel-ссылки идут через Url::fromUri(). Якоря и опасные
   * схемы (javascript:, data:) отбрасываются.
   */
  private function resolveUrl(string $value, CacheableMetadata $metadata): ?string {
    $value = trim($value);
    if ($value === '' || str_starts_with($value, '#')) {
      return NULL;
    }
    try {
      if (str_starts_with($value, '//')) {
        return NULL;
      }
      if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $value)) {
        if (!preg_match('#^(https?|mailto|tel):#i', $value)) {
          return NULL;
        }
        $url = Url::fromUri($value);
      }
      else {
        $url = Url::fromUserInput('/' . ltrim($value, '/'));
      }
      $generated = $url->toString(TRUE);
      $metadata->addCacheableDependency($generated);
      return $generated->getGeneratedUrl();
    }
    catch (\Throwable) {
      return NULL;
    }
  }

  /**
   * Генерирует URL сущности и забирает его кэш-метаданные.
   */
  private function generateUrl(Url $url, CacheableMetadata $metadata): ?string {
    try {
      $generated = $url->toString(TRUE);
      $metadata->addCacheableDependency($generated);
      return $generated->getGeneratedUrl();
    }
    catch (\Throwable) {
      return NULL;
    }
  }

  /**
   * Приводит значение настройки к обрезанной строке.
   */
  private function text(mixed $value): string {
    return is_scalar($value) ? trim((string) $value) : '';
  }

}
