<?php

declare(strict_types=1);

namespace Drupal\astro_public;

use Drupal\Component\Utility\Unicode;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\link\LinkItemInterface;
use Drupal\node\NodeInterface;

/**
 * Готовит данные для страниц «Читать», «Магазин», книги, автора и page-нод.
 *
 * Шаблоны не считают цены, статусы и ссылки: всё приходит готовыми массивами.
 * Все сущностные данные подгружаются только опубликованными; пустые значения
 * остаются пустыми, чтобы шаблон показал честное состояние вместо выдумки.
 */
final class PublicContentBuilder {

  use StringTranslationTrait;

  /**
   * Статусы изданий: машинный ключ => подпись и модификатор бейджа.
   */
  private const STATUS_MAP = [
    'v_prodazhe' => ['label' => 'В продаже', 'modifier' => 'success'],
    'predzakaz' => ['label' => 'Предзаказ', 'modifier' => 'gold'],
    'net_dannyh' => ['label' => 'Нет данных', 'modifier' => 'neutral'],
  ];

  /**
   * Навигация по страницам помощи и документов: алиас => подпись и eyebrow.
   */
  private const DOC_NAV = [
    '/help' => ['label' => 'Помощь', 'eyebrow' => 'Помощь'],
    '/rules' => ['label' => 'Правила сообщества', 'eyebrow' => 'Документы'],
    '/terms' => ['label' => 'Пользовательское соглашение', 'eyebrow' => 'Документы'],
    '/privacy' => ['label' => 'Политика конфиденциальности', 'eyebrow' => 'Документы'],
    '/offer' => ['label' => 'Оферта', 'eyebrow' => 'Документы'],
    '/contacts' => ['label' => 'Контакты', 'eyebrow' => 'Помощь'],
  ];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly LinkBuilder $links,
    private readonly LoggerChannelInterface $logger,
  ) {}

  /**
   * Возвращает массив настроек страницы из astro_public.settings.
   */
  public function pageConfig(string $key): array {
    $value = $this->configFactory->get('astro_public.settings')->get($key);
    return is_array($value) ? $value : [];
  }

  /**
   * Подписи витрины из shop_page.labels с запасными значениями.
   */
  public function labels(): array {
    $page = $this->pageConfig('shop_page');
    $labels = $page['labels'] ?? [];
    return is_array($labels) ? $labels : [];
  }

  /**
   * Подпись витрины по ключу.
   */
  public function label(string $key, string $default = ''): string {
    $labels = $this->labels();
    $value = trim((string) ($labels[$key] ?? ''));
    return $value !== '' ? $value : $default;
  }

  /**
   * Пустые состояния страницы «Читать».
   */
  public function readEmpty(): array {
    return $this->pageConfig('read_empty');
  }

  /**
   * Пустые состояния страницы «Магазин».
   */
  public function shopEmpty(): array {
    return $this->pageConfig('shop_empty');
  }

  /**
   * Опубликованные книги в стабильном порядке (сначала первый том).
   *
   * @return \Drupal\node\NodeInterface[]
   *   Список узлов book.
   */
  public function books(): array {
    try {
      $nids = $this->entityTypeManager->getStorage('node')->getQuery()
        ->accessCheck(TRUE)
        ->condition('type', 'book')
        ->condition('status', 1)
        ->sort('created', 'ASC')
        ->sort('nid', 'ASC')
        ->execute();
    }
    catch (\Throwable $e) {
      $this->logger->warning('Не удалось загрузить книги: @message', ['@message' => $e->getMessage()]);
      return [];
    }

    if (!$nids) {
      return [];
    }

    $nodes = $this->entityTypeManager->getStorage('node')->loadMultiple($nids);
    $books = [];
    foreach ($nids as $nid) {
      $node = $nodes[$nid] ?? NULL;
      if ($node instanceof NodeInterface && $node->isPublished()) {
        $books[] = $node;
      }
    }

    return $books;
  }

  /**
   * Позиция книги среди опубликованных (1, 2, ...); 0 - не найдена.
   */
  public function bookPosition(int $nid): int {
    foreach ($this->books() as $index => $book) {
      if ((int) $book->id() === $nid) {
        return $index + 1;
      }
    }
    return 0;
  }

  /**
   * UTM-метка товара: book1 / book2 для двух томов, иначе book{nid}.
   */
  public function bookUtmContent(int $nid): string {
    return match ($this->bookPosition($nid)) {
      1 => 'book1',
      2 => 'book2',
      default => 'book' . $nid,
    };
  }

  /**
   * Короткое название книги: «Астровитянка. Космический Маугли» -> «Космический Маугли».
   *
   * Полное название остаётся в h1 страницы книги и в заголовке браузера.
   */
  public function shortTitle(NodeInterface $book): string {
    $title = trim((string) $book->label());
    $short = preg_replace('/^\s*Астровитянка\.?\s+/u', '', $title) ?? $title;
    $short = trim($short);
    return $short !== '' ? $short : $title;
  }

  /**
   * Данные карточки книги для витрины /shop.
   */
  public function shopCard(NodeInterface $book, int $position): array {
    $utmContent = match ($position) {
      1 => 'book1',
      2 => 'book2',
      default => 'book' . $book->id(),
    };

    return [
      'nid' => (int) $book->id(),
      'eyebrow' => $position > 0 ? (string) $this->t('Книга @number', ['@number' => $position]) : (string) $this->t('Книга'),
      'title' => (string) $book->label(),
      'short_title' => $this->shortTitle($book),
      'url' => $book->toUrl()->toString(),
      'cover' => $this->coverRender($book),
      'covers' => $this->bookCovers($book),
      'summary' => $this->plainText($book, 'field_annotation', 190),
      'age_rating' => $this->fieldValue($book, 'field_age_rating'),
      'shop' => $this->bookShop($book, $utmContent),
    ];
  }

  /**
   * Данные книги для раздела «Читать».
   */
  public function readItem(NodeInterface $book, int $position): array {
    $excerpt = $this->textRender($book, 'field_excerpt');
    $annotation = $this->textRender($book, 'field_annotation');
    $summary = $this->plainText($book, 'field_annotation', 230);

    if ($excerpt !== NULL) {
      $state = 'excerpt';
    }
    elseif ($summary !== '' || $annotation !== NULL) {
      $state = 'pending';
    }
    else {
      $state = 'empty';
    }

    return [
      'nid' => (int) $book->id(),
      'eyebrow' => $position > 0 ? (string) $this->t('Книга @number', ['@number' => $position]) : (string) $this->t('Книга'),
      'title' => (string) $book->label(),
      'short_title' => $this->shortTitle($book),
      'url' => $book->toUrl()->toString(),
      'cover' => $this->coverRender($book),
      'covers' => $this->bookCovers($book),
      'excerpt' => $excerpt,
      'annotation' => $annotation,
      'summary' => $summary,
      'state' => $state,
      'age_rating' => $this->fieldValue($book, 'field_age_rating'),
      'shop_link' => $this->links->routeLink('astro_public.shop', [], [], '/shop'),
    ];
  }

  /**
   * Данные блока «Магазин» на странице книги и карточки на /shop.
   *
   * @param \Drupal\node\NodeInterface $book
   *   Узел книги.
   * @param string $utmContent
   *   utm_content для ссылки покупки (book1, book2, ...).
   *
   * @return array<string, mixed>
   *   Цена, статус, SKU, кнопка покупки, честные состояния и юридические ссылки.
   */
  public function bookShop(NodeInterface $book, string $utmContent): array {
    $price = $this->formatPrice($book->hasField('field_price') && !$book->get('field_price')->isEmpty() ? $book->get('field_price')->value : NULL);
    $status = $this->bookStatus($book);
    $sku = $this->fieldValue($book, 'field_sku');

    $cta = NULL;
    $fallback = NULL;
    $contacts = NULL;
    $linkPending = FALSE;

    $own = NULL;
    if ($book->hasField('field_shop_link') && !$book->get('field_shop_link')->isEmpty()) {
      $item = $book->get('field_shop_link')->first();
      if ($item instanceof LinkItemInterface) {
        $own = $this->links->resolveFieldLink($item, $utmContent);
      }
    }

    if ($own !== NULL) {
      $cta = $own + ['label' => $this->bookCtaLabel($status)];
    }
    else {
      // Своей ссылки на карточку нет: честно говорим об этом. Если задан
      // базовый URL магазина, даём запасную кнопку «Открыть магазин»; если нет
      // и его - ведём в «Контакты» (когда страница существует).
      $linkPending = TRUE;
      $fallback = $this->links->getStoreLink(NULL, NULL);
      if ($fallback !== NULL) {
        $fallback['label'] = $this->label('open_shop', (string) $this->t('Открыть магазин'));
      }
      else {
        $contacts = $this->contactLink();
      }
    }

    $legal = $this->legalLinks();

    return [
      'price' => $price,
      'has_price' => $price !== NULL,
      'price_missing' => $this->emptyPriceLabel(),
      'status' => $status,
      'sku' => $sku,
      'cta' => $cta,
      'link_pending' => $linkPending,
      'note' => $this->emptyLinkNote(),
      'fallback_cta' => $fallback,
      'contacts' => $contacts,
      'offer' => $legal['offer'],
      'privacy' => $legal['privacy'],
    ];
  }

  /**
   * Данные комплекта из настроек package.
   *
   * @param \Drupal\node\NodeInterface[] $books
   *   Книги для обложек в карточке комплекта.
   *
   * @return array<string, mixed>
   *   Данные комплекта; enabled = FALSE, если комплект выключен.
   */
  public function packageData(array $books): array {
    $config = $this->configFactory->get('astro_public.settings');
    $package = $config->get('package');
    $package = is_array($package) ? $package : [];

    if (!(bool) ($package['enabled'] ?? TRUE)) {
      return ['enabled' => FALSE];
    }

    $page = $this->pageConfig('shop_page');
    $status = $this->packageStatus(trim((string) ($package['status'] ?? '')));
    $price = $this->formatPrice($package['price'] ?? NULL);
    $url = trim((string) ($package['url'] ?? ''));
    $link = $this->links->getStoreLink($url !== '' ? $url : NULL, 'package');

    $cta = NULL;
    $contacts = NULL;
    if ($link !== NULL) {
      $configured = trim((string) ($page['package_button_label'] ?? ''));
      $cta = $link + ['label' => $this->packageCtaLabel($status, $configured)];
    }
    else {
      $contacts = $this->contactLink();
    }

    $covers = [];
    foreach (array_slice($books, 0, 2) as $book) {
      $cover = $this->coverRender($book);
      if ($cover !== NULL) {
        $covers[] = $cover;
      }
    }

    // Слайды карусели комплекта: обе книги (вертикальные 3D-обложки), затем
    // лицевая и задняя обложка каждой книги по отдельности. Лицевая - из
    // ассетов astro_public/assets/books (как на заглушке), задняя - вырезана
    // из разворота (assets/covers) и содержит цитаты и описание.
    $slides = [];
    $pair = array_slice($books, 0, 2);
    $setItems = [];
    foreach ($pair as $book) {
      $front = $this->bookCovers($book)['front'] ?? NULL;
      if ($front !== NULL) {
        $setItems[] = $front;
      }
    }
    if (count($setItems) === 2) {
      $slides[] = [
        'kind' => 'set',
        'items' => $setItems,
        'caption' => (string) $this->t('Комплект: две книги'),
      ];
    }
    foreach ($pair as $index => $book) {
      $coversForBook = $this->bookCovers($book);
      $number = $index + 1;
      $shortTitle = $this->shortTitle($book);
      if (!empty($coversForBook['front'])) {
        $slides[] = [
          'kind' => 'single',
          'side' => 'front',
          'title' => $shortTitle,
          'image' => $coversForBook['front'],
          'caption' => (string) $this->t('Книга @num. Лицевая обложка', ['@num' => $number]),
        ];
      }
      if (!empty($coversForBook['back'])) {
        $slides[] = [
          'kind' => 'single',
          'side' => 'back',
          'title' => $shortTitle,
          'image' => $coversForBook['back'],
          'caption' => (string) $this->t('Книга @num. Задняя обложка: цитаты и отзывы', ['@num' => $number]),
        ];
      }
    }

    $legal = $this->legalLinks();
    $titleFallback = $this->label('package_title_fallback', (string) $this->t('Комплект из двух книг'));

    return [
      'enabled' => TRUE,
      'title' => trim((string) ($package['title'] ?? '')) ?: $titleFallback,
      'description' => trim((string) ($package['description'] ?? '')),
      'price' => $price,
      'has_price' => $price !== NULL,
      'price_missing' => $this->emptyPriceLabel(),
      'status' => $status,
      'sku' => trim((string) ($package['sku'] ?? '')),
      'cta' => $cta,
      'link_pending' => $link === NULL,
      'note' => $this->emptyLinkNote(),
      'contacts' => $contacts,
      'covers' => $covers,
      'slides' => $slides,
      'package_note' => trim((string) ($page['package_note'] ?? '')),
      'legal' => $legal,
    ];
  }

  /**
   * Блок «Вселенная» для страницы книги: 3 опубликованные точки.
   *
   * @return array<int, array<string, mixed>>
   *   Карточки точек; пустой массив, если точек нет.
   */
  public function universePoints(int $limit = 3): array {
    try {
      $nids = $this->entityTypeManager->getStorage('node')->getQuery()
        ->accessCheck(TRUE)
        ->condition('type', 'universe_point')
        ->condition('status', 1)
        ->sort('created', 'ASC')
        ->sort('nid', 'ASC')
        ->range(0, $limit)
        ->execute();
    }
    catch (\Throwable $e) {
      $this->logger->warning('Не удалось загрузить точки вселенной: @message', ['@message' => $e->getMessage()]);
      return [];
    }

    if (!$nids) {
      return [];
    }

    $nodes = $this->entityTypeManager->getStorage('node')->loadMultiple($nids);
    $points = [];
    foreach ($nids as $nid) {
      $node = $nodes[$nid] ?? NULL;
      if (!$node instanceof NodeInterface || !$node->isPublished()) {
        continue;
      }

      $type = '';
      if ($node->hasField('field_type') && !$node->get('field_type')->isEmpty()) {
        $term = $node->get('field_type')->entity;
        if ($term instanceof EntityInterface) {
          $type = (string) $term->label();
        }
      }

      $points[] = [
        'nid' => (int) $node->id(),
        'title' => (string) $node->label(),
        'url' => $node->toUrl()->toString(),
        'image' => $this->firstImageRender($node, 'field_image'),
        'type' => $type,
        'description' => $this->plainText($node, 'field_description', 140),
      ];
    }

    return $points;
  }

  /**
   * Связанные материалы для страницы книги.
   *
   * Порядок источников: статьи, явно связанные с книгой (field_related),
   * новости автора книги, материалы точек вселенной из блока «Вселенная».
   * Выводятся только опубликованные материалы.
   *
   * @param \Drupal\node\NodeInterface $book
   *   Книга.
   * @param array<int, array<string, mixed>> $universe
   *   Точки из universePoints().
   * @param int $limit
   *   Максимум карточек.
   *
   * @return array<int, array<string, mixed>>
   *   Карточки связанных материалов.
   */
  public function relatedMaterials(NodeInterface $book, array $universe = [], int $limit = 3): array {
    $ids = [];

    // 1. Статьи, явно связанные с книгой.
    $ids = array_merge($ids, $this->articleIdsReferencing((int) $book->id(), $limit));

    // 2. Новости автора книги.
    if ($book->hasField('field_author') && !$book->get('field_author')->isEmpty()) {
      foreach ($book->get('field_author') as $authorRef) {
        $author = $authorRef->entity;
        if ($author instanceof NodeInterface && $author->hasField('field_news')) {
          foreach ($author->get('field_news') as $newsRef) {
            $ids[] = (int) $newsRef->target_id;
          }
        }
      }
    }

    // 3. Материалы, связанные с точками вселенной, которые показываем рядом.
    $pointNids = [];
    foreach ($universe as $point) {
      $pointNids[] = (int) ($point['nid'] ?? 0);
    }
    $pointNids = array_values(array_filter($pointNids));
    if ($pointNids !== []) {
      $points = $this->entityTypeManager->getStorage('node')->loadMultiple($pointNids);
      foreach ($points as $point) {
        if ($point instanceof NodeInterface && $point->hasField('field_related')) {
          foreach ($point->get('field_related') as $relatedRef) {
            $ids[] = (int) $relatedRef->target_id;
          }
        }
      }
    }

    $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
    if ($ids === []) {
      return [];
    }

    $nodes = $this->entityTypeManager->getStorage('node')->loadMultiple($ids);
    $items = [];
    foreach ($ids as $id) {
      $node = $nodes[$id] ?? NULL;
      if (!$node instanceof NodeInterface || !$node->isPublished() || (int) $node->id() === (int) $book->id()) {
        continue;
      }
      $items[] = $this->relatedCard($node);
      if (count($items) >= $limit) {
        break;
      }
    }

    return $items;
  }

  /**
   * Данные для node--book: магазин, вселенная, связанные материалы, ссылки.
   */
  public function bookPage(NodeInterface $book): array {
    $position = $this->bookPosition((int) $book->id());
    $utmContent = match ($position) {
      1 => 'book1',
      2 => 'book2',
      default => 'book' . $book->id(),
    };
    $shop = $this->bookShop($book, $utmContent);
    $universe = $this->universePoints(3);
    $related = $this->relatedMaterials($book, $universe, 3);

    // Честное пустое состояние блока «Отрывок»: тексты берём из настроек
    // страницы «Читать», чтобы формулировки не расходились с /read.
    $readPage = $this->pageConfig('read_page');
    $readCardLabels = is_array($readPage['card_labels'] ?? NULL) ? $readPage['card_labels'] : [];
    $excerpt = [
      'eyebrow' => trim((string) ($readPage['excerpt_eyebrow'] ?? '')) ?: (string) $this->t('Отрывок'),
      'pending_title' => trim((string) ($readPage['excerpts_pending_title'] ?? '')) ?: (string) $this->t('Отрывок готовится'),
      'pending_note' => trim((string) ($readPage['excerpts_pending_note'] ?? '')),
      'read_label' => trim((string) ($readCardLabels['read'] ?? '')) ?: (string) $this->t('Читать на сайте'),
    ];

    return [
      'position' => $position,
      'eyebrow' => $position > 0 ? (string) $this->t('Книга @number', ['@number' => $position]) : (string) $this->t('Книга'),
      'short_title' => $this->shortTitle($book),
      'covers' => $this->bookCovers($book),
      'shop' => $shop,
      'universe' => $universe,
      'related' => $related,
      'universe_link' => $this->links->routeLink('astro_universe.page', [], [], '/universe'),
      'universe_all_label' => (string) $this->t('Вся карта'),
      'shop_link' => $this->links->routeLink('astro_public.shop', [], [], '/shop'),
      'shop_all_label' => (string) $this->t('Все издания'),
      'excerpt' => $excerpt,
      'read_link' => $this->links->routeLink('astro_public.read', [], [], '/read'),
      'labels' => $this->labels(),
    ];
  }

  /**
   * Данные для node--page: eyebrow, вид страницы и навигация по документам.
   */
  public function pageDoc(NodeInterface $page): array {
    $alias = $this->links->aliasForNode($page);
    $current = self::DOC_NAV[$alias] ?? NULL;

    $nav = [];
    foreach (self::DOC_NAV as $path => $info) {
      $link = $this->links->aliasLink($path);
      if ($link === NULL) {
        continue;
      }
      $nav[] = [
        'label' => $info['label'],
        'url' => $link['url'],
        'active' => $path === $alias,
      ];
    }

    if ($current !== NULL) {
      $eyebrow = $current['eyebrow'];
      $kind = str_starts_with($alias, '/help') || $alias === '/contacts' ? 'help' : 'legal';
    }
    else {
      $eyebrow = 'Страница';
      $kind = 'page';
    }

    // Тексты правовых страниц приходят черновиками: первый абзац тела
    // начинается с <p><strong>Черновик.</strong>. Пока он есть, показываем
    // плашку .ast-doc--draft; после утверждения абзац и класс убираются.
    $draft = FALSE;
    if ($page->hasField('field_body') && !$page->get('field_body')->isEmpty()) {
      $body = (string) $page->get('field_body')->value;
      $draft = (bool) preg_match('/^\s*<p>\s*<strong>\s*Черновик\./u', $body);
    }

    return [
      'kind' => $kind,
      'eyebrow' => $eyebrow,
      'alias' => $alias,
      'draft' => $draft,
      'nav' => $nav,
    ];
  }

  /**
   * Юридические ссылки магазина: оферта, политика, помощь.
   *
   * @return array{offer: array|null, privacy: array|null, help: array|null}
   *   Ссылки с подписями; NULL, если ссылка не настроена или страницы нет.
   */
  public function legalLinks(): array {
    $page = $this->pageConfig('shop_page');

    $offer = $this->links->getOfferLink();
    if ($offer !== NULL) {
      $label = trim((string) ($page['legal_offer_label'] ?? ''));
      $offer['label'] = $label !== '' ? $label : (string) $this->t('Публичная оферта');
    }

    $privacy = $this->links->getPrivacyLink();
    if ($privacy !== NULL) {
      $label = trim((string) ($page['legal_privacy_label'] ?? ''));
      $privacy['label'] = $label !== '' ? $label : (string) $this->t('Политика конфиденциальности');
    }

    $help = $this->links->aliasLink('/help');
    if ($help !== NULL) {
      $label = trim((string) ($page['legal_help_label'] ?? ''));
      $help['label'] = $label !== '' ? $label : (string) $this->t('Помощь');
    }

    return [
      'offer' => $offer,
      'privacy' => $privacy,
      'help' => $help,
    ];
  }

  /**
   * Статус издания по полю field_status (с подписью из настроек поля).
   */
  public function bookStatus(NodeInterface $book): array {
    $value = $this->fieldValue($book, 'field_status');
    $label = '';

    if ($value !== '' && $book->hasField('field_status') && !$book->get('field_status')->isEmpty()) {
      $options = $this->allowedValues($book, 'field_status');
      if (isset($options[$value]) && $options[$value] !== '') {
        $label = (string) $options[$value];
      }
    }

    // Если подпись в настройках поля не нашлась, statusInfo подставит
    // известную подпись по машинному ключу или «Статус уточняется».
    return $this->statusInfo($value, $label);
  }

  /**
   * Статус комплекта из настроек package.
   */
  public function packageStatus(string $value): array {
    return $this->statusInfo($value);
  }

  /**
   * Подпись и модификатор статуса.
   *
   * @param string $key
   *   Машинное значение статуса.
   * @param string $label
   *   Подпись из поля; пусто - из карты статусов или «Статус уточняется».
   *
   * @return array{key: string, label: string, modifier: string, known: bool}
   *   Описание статуса для шаблона.
   */
  public function statusInfo(string $key, string $label = ''): array {
    $key = trim($key);
    if ($key === '') {
      return [
        'key' => '',
        'label' => $this->label('status_pending', (string) $this->t('Статус уточняется')),
        'modifier' => 'neutral',
        'known' => FALSE,
      ];
    }

    $known = isset(self::STATUS_MAP[$key]);
    $defaults = self::STATUS_MAP[$key] ?? ['label' => $key, 'modifier' => 'neutral'];

    if ($label === '') {
      $label = $known ? (string) $this->t($defaults['label']) : $this->label('status_pending', (string) $this->t('Статус уточняется'));
    }

    return [
      'key' => $key,
      'label' => $label,
      'modifier' => $defaults['modifier'],
      'known' => $known,
    ];
  }

  /**
   * Форматирует цену в рублях: 2 000 ₽, 4 000 ₽.
   */
  public function formatPrice(mixed $value): ?string {
    if ($value === NULL || $value === '' || !is_numeric($value)) {
      return NULL;
    }
    $number = (float) $value;
    if ($number < 0) {
      return NULL;
    }
    $decimals = abs($number - round($number)) > 0.00001 ? 2 : 0;

    return number_format($number, $decimals, ',', ' ') . ' ₽';
  }

  /**
   * Возвращает значение текстового/строкового поля или пустую строку.
   */
  private function fieldValue(NodeInterface $node, string $fieldName): string {
    if (!$node->hasField($fieldName) || $node->get($fieldName)->isEmpty()) {
      return '';
    }

    return trim((string) $node->get($fieldName)->value);
  }

  /**
   * Допустимые значения list-поля: ключ => подпись.
   *
   * @return array<string, string>
   *   Значения поля.
   */
  private function allowedValues(NodeInterface $node, string $fieldName): array {
    $definition = $node->get($fieldName)->getFieldDefinition();
    $options = $definition->getSetting('allowed_values');
    if ((!is_array($options) || $options === [])) {
      $function = $definition->getSetting('allowed_values_function');
      if (is_string($function) && function_exists($function)) {
        try {
          $options = $function($definition->getFieldStorageDefinition());
        }
        catch (\Throwable) {
          $options = [];
        }
      }
    }

    $flat = [];
    foreach ((array) $options as $key => $option) {
      if (is_array($option)) {
        foreach ($option as $subKey => $subLabel) {
          $flat[(string) $subKey] = (string) $subLabel;
        }
      }
      else {
        $flat[(string) $key] = (string) $option;
      }
    }

    return $flat;
  }

  /**
   * Подпись кнопки покупки для книги.
   */
  private function bookCtaLabel(array $status): string {
    return match ($status['key']) {
      'v_prodazhe' => $this->label('buy', (string) $this->t('Купить')),
      'predzakaz' => $this->label('preorder', (string) $this->t('Оформить предзаказ')),
      default => $this->label('open_shop', (string) $this->t('Перейти в магазин')),
    };
  }

  /**
   * Подпись кнопки комплекта: из настройки для предзаказа, иначе по статусу.
   */
  private function packageCtaLabel(array $status, string $configured): string {
    return match ($status['key']) {
      'v_prodazhe' => (string) $this->t('Купить комплект'),
      'predzakaz' => $configured !== '' ? $configured : $this->label('preorder', (string) $this->t('Оформить предзаказ')),
      default => $this->label('open_shop', (string) $this->t('Перейти в магазин')),
    };
  }

  /**
   * Подпись пустой цены: shop_empty.no_price.title, labels.price_pending.
   */
  private function emptyPriceLabel(): string {
    $empty = $this->shopEmpty();
    $title = trim((string) ($empty['no_price']['title'] ?? ''));
    if ($title !== '') {
      return $title;
    }
    return $this->label('price_pending', (string) $this->t('Цена уточняется'));
  }

  /**
   * Текст отсутствующей ссылки: заголовок и пояснение из shop_empty.no_link.
   */
  private function emptyLinkNote(): string {
    $empty = $this->shopEmpty();
    $noLink = $empty['no_link'] ?? [];
    $title = trim((string) ($noLink['title'] ?? ''));
    if ($title === '') {
      $title = $this->label('link_pending', (string) $this->t('Ссылка на магазин уточняется'));
    }
    $text = trim((string) ($noLink['text'] ?? ''));
    if ($text === '') {
      return $title;
    }

    return rtrim($title, '.') . '. ' . $text;
  }

  /**
   * Ссылка на «Контакты», если страница опубликована.
   */
  private function contactLink(): ?array {
    $link = $this->links->aliasLink('/contacts');
    if ($link === NULL) {
      return NULL;
    }
    $link['label'] = (string) $this->t('Написать нам');
    return $link;
  }

  /**
   * Карточка связанного материала.
   */
  private function relatedCard(NodeInterface $node): array {
    $imageField = '';
    foreach (['field_image', 'field_event_image', 'field_cover'] as $candidate) {
      if ($node->hasField($candidate) && !$node->get($candidate)->isEmpty()) {
        $imageField = $candidate;
        break;
      }
    }

    $leadField = '';
    foreach (['field_lead', 'field_body', 'field_description'] as $candidate) {
      if ($node->hasField($candidate) && !$node->get($candidate)->isEmpty()) {
        $leadField = $candidate;
        break;
      }
    }

    return [
      'nid' => (int) $node->id(),
      'title' => (string) $node->label(),
      'url' => $node->toUrl()->toString(),
      'image' => $imageField !== '' ? $this->firstImageRender($node, $imageField) : NULL,
      'eyebrow' => $this->contentTypeLabel($node->bundle()),
      'lead' => $leadField !== '' ? $this->plainText($node, $leadField, 140) : '',
    ];
  }

  /**
   * Подпись типа материала для связанных карточек.
   */
  private function contentTypeLabel(string $bundle): string {
    return match ($bundle) {
      'article' => (string) $this->t('Материал'),
      'universe_point' => (string) $this->t('Вселенная'),
      'event' => (string) $this->t('Событие'),
      'book' => (string) $this->t('Книга'),
      default => (string) $this->t('Материал'),
    };
  }

  /**
   * Статьи, у которых field_related ссылается на книгу.
   *
   * @return int[]
   *   ID статей.
   */
  private function articleIdsReferencing(int $nid, int $limit): array {
    try {
      $ids = $this->entityTypeManager->getStorage('node')->getQuery()
        ->accessCheck(TRUE)
        ->condition('type', 'article')
        ->condition('status', 1)
        ->condition('field_related.target_id', $nid)
        ->sort('created', 'DESC')
        ->range(0, $limit)
        ->execute();
    }
    catch (\Throwable $e) {
      $this->logger->warning('Не удалось найти связанные статьи: @message', ['@message' => $e->getMessage()]);
      return [];
    }

    return array_map('intval', $ids);
  }

  /**
   * Первое изображение поля в виде render-массива (или NULL).
   */
  private function firstImageRender(NodeInterface $node, string $fieldName): ?array {
    if ($fieldName === '' || !$node->hasField($fieldName) || $node->get($fieldName)->isEmpty()) {
      return NULL;
    }

    try {
      $item = $node->get($fieldName)->first();
      if ($item === NULL) {
        return NULL;
      }

      return $this->entityTypeManager->getViewBuilder('node')->viewFieldItem($item, [
        'type' => 'image',
        'label' => 'hidden',
        'settings' => [
          'image_link' => '',
          'image_style' => '',
          'image_loading' => ['attribute' => 'lazy'],
        ],
      ]);
    }
    catch (\Throwable $e) {
      $this->logger->warning('Не удалось подготовить изображение @field: @message', [
        '@field' => $fieldName,
        '@message' => $e->getMessage(),
      ]);
      return NULL;
    }
  }

  /**
   * Обложки книги для страниц книги, магазина и раздела «Читать».
   *
   * Для двух книг цикла используем подготовленные ассеты:
   * - лицевая - вертикальная 3D-обложка (assets/books/bookN.webp, как на
   *   заглушке), с прозрачным фоном;
   * - задняя - левая половина разворота (assets/covers/bookN-back.webp)
   *   с цитатами и описанием.
   * Разворот целиком (2469x1672) нигде не выводится. Если книга не опознана
   * или ассетов нет, отдаём render-массив field_cover: шаблоны обрежут его
   * CSS-ом на лицевую/заднюю половину.
   *
   * @return array{front: array<string, mixed>|null, back: array<string, mixed>|null}
   *   Слайды обложек: ['url' => ..., 'alt' => ...] для ассета или
   *   ['render' => ..., 'side' => 'front'|'back', 'alt' => ...] для поля.
   */
  public function bookCovers(NodeInterface $book): array {
    $key = $this->coverKey($book);
    if ($key !== NULL) {
      $front = $this->coverAsset($key, 'front', $book);
      $back = $this->coverAsset($key, 'back', $book);
      if ($front !== NULL && $back !== NULL) {
        return ['front' => $front, 'back' => $back];
      }
    }

    $render = $this->coverRender($book);
    if ($render === NULL) {
      return ['front' => NULL, 'back' => NULL];
    }

    $label = (string) $book->label();
    return [
      'front' => [
        'render' => $render,
        'side' => 'front',
        'alt' => $label . ' - лицевая обложка',
      ],
      'back' => [
        'render' => $render,
        'side' => 'back',
        'alt' => $label . ' - задняя обложка с цитатами и описанием',
      ],
    ];
  }

  /**
   * Ключ книги для ассетов обложек: book1 / book2 (или NULL).
   *
   * Определяем по названию («Маугли» - первая, «катастрофы» - вторая), а для
   * страховки - по nid 2 и 3. Третья книга и переименование не ломают
   * страницу: сработает запасной вариант с обрезкой field_cover.
   */
  private function coverKey(NodeInterface $book): ?string {
    $title = mb_strtolower((string) $book->label());
    if (str_contains($title, 'маугли')) {
      return 'book1';
    }
    if (str_contains($title, 'катастроф')) {
      return 'book2';
    }

    return match ((int) $book->id()) {
      2 => 'book1',
      3 => 'book2',
      default => NULL,
    };
  }

  /**
   * URL подготовленного ассета обложки (лицевая или задняя) либо NULL.
   *
   * @return array{url: string, alt: string}|null
   */
  private function coverAsset(string $key, string $side, NodeInterface $book): ?array {
    $relative = $side === 'front'
      ? 'assets/books/' . $key . '.webp'
      : 'assets/covers/' . $key . '-back.webp';

    $modulePath = \Drupal::service('extension.list.module')->getPath('astro_public');
    if (!is_file(DRUPAL_ROOT . '/' . $modulePath . '/' . $relative)) {
      return NULL;
    }

    $basePath = rtrim(\Drupal::request()->getBasePath(), '/');
    $label = (string) $book->label();

    return [
      'url' => $basePath . '/' . $modulePath . '/' . $relative,
      'alt' => $side === 'front'
        ? $label . ' - лицевая обложка'
        : $label . ' - задняя обложка с цитатами и описанием',
    ];
  }

  /**
   * Обложка книги в виде render-массива (или NULL).
   */
  private function coverRender(NodeInterface $book): ?array {
    if (!$book->hasField('field_cover') || $book->get('field_cover')->isEmpty()) {
      return NULL;
    }

    try {
      return $this->entityTypeManager->getViewBuilder('node')->viewField($book->get('field_cover'), [
        'type' => 'image',
        'label' => 'hidden',
        'settings' => [
          'image_link' => '',
          'image_style' => '',
          'image_loading' => ['attribute' => 'lazy'],
        ],
      ]);
    }
    catch (\Throwable $e) {
      $this->logger->warning('Не удалось подготовить обложку книги: @message', ['@message' => $e->getMessage()]);
      return NULL;
    }
  }

  /**
   * Будут ли в блоке комментариев видимые материалы или форма.
   *
   * Нужно для заголовка «Отзывы»/«Комментарии»: у анонима без прав на
   * комментарии поле рендерится пустым, и заголовок над пустотой не нужен.
   */
  public function commentsVisible(NodeInterface $node): bool {
    if (!$node->hasField('field_comments') || $node->get('field_comments')->isEmpty()) {
      return FALSE;
    }

    $account = \Drupal::currentUser();
    $count = 0;
    foreach ($node->get('field_comments') as $item) {
      $count += (int) ($item->comment_count ?? 0);
    }

    if ($count > 0 && $account->hasPermission('access comments')) {
      return TRUE;
    }

    $fieldDefinition = $node->getFieldDefinition('field_comments');
    $settings = $fieldDefinition ? $fieldDefinition->getSettings() : [];
    $anonymousAllowed = !empty($settings['anonymous']);
    return $account->hasPermission('post comments') && (!$account->isAnonymous() || $anonymousAllowed);
  }

  /**
   * Комментарии материала в виде render-массива (или NULL).
   *
   * Нужны, когда поле field_comments скрыто в display, но отзывы/комментарии
   * на странице должны быть: шаблон выводит этот блок вместо content-поля.
   * Если поле уже включено в display, шаблон берёт content.field_comments и
   * этот метод не используется.
   */
  public function commentsRender(NodeInterface $node): ?array {
    if (!$node->hasField('field_comments') || $node->get('field_comments')->isEmpty()) {
      return NULL;
    }

    try {
      return $this->entityTypeManager->getViewBuilder('node')->viewField($node->get('field_comments'), [
        'type' => 'comment_default',
        'label' => 'hidden',
        'settings' => [
          'view_mode' => 'default',
          'pager_id' => 0,
        ],
      ]);
    }
    catch (\Throwable $e) {
      $this->logger->warning('Не удалось подготовить комментарии: @message', ['@message' => $e->getMessage()]);
      return NULL;
    }
  }

  /**
   * Текстовое поле в виде render-массива (или NULL, если пусто).
   */
  private function textRender(NodeInterface $node, string $fieldName): ?array {
    if (!$node->hasField($fieldName) || $node->get($fieldName)->isEmpty()) {
      return NULL;
    }

    try {
      return $this->entityTypeManager->getViewBuilder('node')->viewField($node->get($fieldName), [
        'type' => 'text_default',
        'label' => 'hidden',
        'settings' => [],
      ]);
    }
    catch (\Throwable $e) {
      $this->logger->warning('Не удалось подготовить поле @field: @message', [
        '@field' => $fieldName,
        '@message' => $e->getMessage(),
      ]);
      return NULL;
    }
  }

  /**
   * Текст поля без HTML, обрезанный по словам.
   */
  private function plainText(NodeInterface $node, string $fieldName, int $length = 160): string {
    if (!$node->hasField($fieldName) || $node->get($fieldName)->isEmpty()) {
      return '';
    }

    $raw = (string) $node->get($fieldName)->value;
    // Блочные теги заменяем пробелом, иначе текст соседних абзацев склеится.
    $raw = preg_replace('#</?(?:p|div|br|li|ul|ol|h[1-6]|blockquote|figure|figcaption)(?:\s[^>]*)?/?>#i', ' ', $raw) ?? $raw;
    $text = strip_tags($raw);
    $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
    $text = trim($text);
    if ($text === '') {
      return '';
    }

    return Unicode::truncate($text, $length, TRUE, TRUE);
  }

}
