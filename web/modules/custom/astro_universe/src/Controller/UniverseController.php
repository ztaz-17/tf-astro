<?php

declare(strict_types=1);

namespace Drupal\astro_universe\Controller;

use Drupal\astro_universe\UniverseTypes;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Url;
use Drupal\file\FileInterface;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\TermInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Страница «Вселенная»: карта опубликованных точек и списочный вид.
 *
 * Маршрут GET /universe (astro_universe.page). Контроллер собирает
 * опубликованные universe_point, раскладывает координаты в проценты
 * (0..100, для карты клампятся в 6..94) и отдаёт шаблону:
 * - points: id, title, description, map_label (короткое имя для карты),
 *   type_name (название термина), type_key, x, y, url, image_url, image_alt,
 *   has_coords;
 * - types: фильтры all + типы с ключами location/hero/technology/science
 *   (или term-{tid} для нестандартных терминов), подписью, количеством и
 *   ссылкой с ?type=...;
 * - active_type, visible_count, mapped_visible_count, has_mapped_points.
 *
 * Сервер учитывает ?type=...: неподходящие точки и карточки получают
 * hidden, поэтому фильтры работают и без JavaScript. JS перехватывает
 * клики и переключает hidden на месте, не перезагружая страницу.
 */
final class UniverseController extends ControllerBase {

  /**
   * Максимальная длина анонса описания в карточке.
   */
  private const SUMMARY_LENGTH = 180;

  /**
   * Нижняя граница координаты на карте (проценты).
   */
  private const COORD_MIN = 6;

  /**
   * Верхняя граница координаты на карте (проценты).
   */
  private const COORD_MAX = 94;

  /**
   * Конструктор контроллера.
   */
  public function __construct(
    private readonly FileUrlGeneratorInterface $fileUrlGenerator,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('file_url_generator'),
    );
  }

  /**
   * Собирает и возвращает страницу «Вселенная».
   */
  public function page(Request $request): array {
    $nodeStorage = $this->entityTypeManager()->getStorage('node');
    $nids = $nodeStorage->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', 'universe_point')
      ->condition('status', 1)
      ->sort('nid', 'ASC')
      ->execute();
    $nodes = $nids ? $nodeStorage->loadMultiple($nids) : [];

    $points = [];
    $counts = [];
    $mappedCounts = [];
    $extraTypes = [];
    $total = 0;
    $mappedTotal = 0;

    foreach ($nodes as $node) {
      if (!$node instanceof NodeInterface || $node->bundle() !== 'universe_point' || !$node->isPublished()) {
        continue;
      }

      $nid = (int) $node->id();
      $title = trim((string) $node->label());
      if ($title === '') {
        $title = 'Точка ' . $nid;
      }

      $typeKey = 'none';
      $typeName = '';
      $term = $node->hasField('field_type') ? $node->get('field_type')->entity : NULL;
      if ($term instanceof TermInterface) {
        $typeName = trim((string) $term->label());
        $tid = (int) $term->id();
        $canonicalKey = UniverseTypes::keyForTerm($tid, $typeName);
        if ($canonicalKey !== NULL) {
          $typeKey = $canonicalKey;
        }
        else {
          $typeKey = 'term-' . $tid;
          $extraTypes[$typeKey] = [
            'label' => $typeName !== '' ? $typeName : ('Тип ' . $tid),
            'weight' => (int) $term->getWeight(),
          ];
        }
      }

      $x = $this->coordinate($node, 'field_coord_x');
      $y = $this->coordinate($node, 'field_coord_y');
      $hasCoords = $x !== NULL && $y !== NULL;

      [$imageUrl, $imageAlt] = $this->image($node, $title);

      $points[] = [
        'id' => $nid,
        'title' => $title,
        'description' => $this->summary($node),
        'map_label' => $this->mapLabel($title),
        'type_name' => $typeName,
        'type_key' => $typeKey,
        'x' => $x,
        'y' => $y,
        'url' => $node->toUrl()->toString(),
        'image_url' => $imageUrl,
        'image_alt' => $imageAlt,
        'has_coords' => $hasCoords,
      ];

      $counts[$typeKey] = ($counts[$typeKey] ?? 0) + 1;
      if ($hasCoords) {
        $mappedCounts[$typeKey] = ($mappedCounts[$typeKey] ?? 0) + 1;
        $mappedTotal++;
      }
      $total++;
    }

    // Фильтры: «Все точки», затем канонические типы в фиксированном порядке,
    // затем нестандартные термины таксономии (если такие есть).
    $types = [[
      'key' => UniverseTypes::ALL_KEY,
      'label' => UniverseTypes::ALL_LABEL,
      'count' => $total,
      'mapped_count' => $mappedTotal,
      'url' => $this->typeUrl(UniverseTypes::ALL_KEY),
    ]];
    foreach (UniverseTypes::CANONICAL as $key => $label) {
      $types[] = [
        'key' => $key,
        'label' => $label,
        'count' => $counts[$key] ?? 0,
        'mapped_count' => $mappedCounts[$key] ?? 0,
        'url' => $this->typeUrl($key),
      ];
    }
    uasort($extraTypes, static function (array $a, array $b): int {
      return [$a['weight'], $a['label']] <=> [$b['weight'], $b['label']];
    });
    foreach ($extraTypes as $key => $info) {
      $types[] = [
        'key' => $key,
        'label' => $info['label'],
        'count' => $counts[$key] ?? 0,
        'mapped_count' => $mappedCounts[$key] ?? 0,
        'url' => $this->typeUrl($key),
      ];
    }

    $allowedKeys = array_column($types, 'key');
    $requestedType = $request->query->get('type');
    $activeType = is_string($requestedType) ? $requestedType : UniverseTypes::ALL_KEY;
    if ($activeType === '' || !in_array($activeType, $allowedKeys, TRUE)) {
      $activeType = UniverseTypes::ALL_KEY;
    }

    $visibleCount = 0;
    $mappedVisibleCount = 0;
    foreach ($types as $type) {
      if ($type['key'] === $activeType) {
        $visibleCount = (int) $type['count'];
        $mappedVisibleCount = (int) $type['mapped_count'];
        break;
      }
    }

    return [
      '#theme' => 'astro_universe_page',
      '#points' => $points,
      '#types' => $types,
      '#active_type' => $activeType,
      '#visible_count' => $visibleCount,
      '#mapped_visible_count' => $mappedVisibleCount,
      '#has_mapped_points' => $mappedTotal > 0,
      '#read_url' => Url::fromUserInput('/read')->toString(),
      '#news_url' => Url::fromUserInput('/news')->toString(),
      '#cache' => [
        'tags' => [
          'node_list',
          'node_list:universe_point',
          'taxonomy_term_list',
          'taxonomy_term_list:universe_type',
        ],
        'contexts' => [
          'languages:language_interface',
          'url.query_args:type',
          'user',
        ],
        'max-age' => Cache::PERMANENT,
      ],
      '#attached' => [
        'library' => [
          'astro_universe/universe',
        ],
      ],
    ];
  }

  /**
   * Возвращает URL фильтра по ключу типа.
   */
  private function typeUrl(string $key): string {
    $options = $key === UniverseTypes::ALL_KEY
      ? []
      : ['query' => ['type' => $key]];

    return Url::fromRoute('astro_universe.page', [], $options)->toString();
  }

  /**
   * Короткое имя точки для карты и подсказки.
   *
   * Берёт часть заголовка до двоеточия («Земля 2252: мир...» -> «Земля
   * 2252»). Если заголовок начинается с вопроса («Как физика помогает...:
   * теория катастроф»), берёт часть после двоеточия и делает её заглавной.
   * Так подсказки на карте остаются короткими, как в макете, без отдельного
   * поля в контент-модели.
   */
  private function mapLabel(string $title): string {
    $pos = mb_strpos($title, ':');
    if ($pos === FALSE) {
      return $title;
    }
    $before = trim(mb_substr($title, 0, $pos));
    $after = trim(mb_substr($title, $pos + 1));
    if ($before === '' || $after === '') {
      return $title;
    }

    $words = preg_split('/\s+/u', $before) ?: [];
    $first = mb_strtolower($words[0] ?? '');
    if (in_array($first, ['как', 'что', 'почему', 'зачем', 'кто', 'где', 'когда', 'какой', 'какая', 'какие'], TRUE)) {
      return mb_strtoupper(mb_substr($after, 0, 1)) . mb_substr($after, 1);
    }

    return $before;
  }

  /**
   * Читает координату точки и клампит её в диапазон карты.
   *
   * Пустое поле возвращает NULL: такая точка остаётся в списке, но не на
   * карте. Значение 0 - валидная координата и превращается в COORD_MIN.
   */
  private function coordinate(NodeInterface $node, string $fieldName): ?int {
    if (!$node->hasField($fieldName)) {
      return NULL;
    }
    $field = $node->get($fieldName);
    if ($field->isEmpty()) {
      return NULL;
    }
    $value = $field->value ?? NULL;
    if ($value === NULL || $value === '' || !is_numeric($value)) {
      return NULL;
    }

    return max(self::COORD_MIN, min(self::COORD_MAX, (int) round((float) $value)));
  }

  /**
   * Готовит анонс описания: чистый текст без разметки, обрезанный по слову.
   */
  private function summary(NodeInterface $node): string {
    if (!$node->hasField('field_description')) {
      return '';
    }
    $raw = (string) ($node->get('field_description')->value ?? '');
    if ($raw === '') {
      return '';
    }

    // Закрывающие блочные теги превращаем в пробел, иначе strip_tags
    // склеит соседние абзацы в одно слово.
    $raw = preg_replace('#<(?:br\s*/?|/(?:p|div|li|h[1-6]|blockquote))>#i', ' $0', $raw) ?? $raw;
    $text = strip_tags($raw);
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = str_replace("\xC2\xA0", ' ', $text);
    $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
    $text = trim($text);
    if ($text === '') {
      return '';
    }
    if (mb_strlen($text) <= self::SUMMARY_LENGTH) {
      return $text;
    }

    $cut = mb_substr($text, 0, self::SUMMARY_LENGTH);
    $space = mb_strrpos($cut, ' ');
    if ($space !== FALSE && $space >= (int) (self::SUMMARY_LENGTH * 0.6)) {
      $cut = mb_substr($cut, 0, $space);
    }
    $cut = preg_replace('/[\s,.;:!?-]+$/u', '', $cut) ?? $cut;

    return $cut . '…';
  }

  /**
   * Возвращает URL и alt изображения точки (пустые строки, если файла нет).
   *
   * @return array{0: string, 1: string}
   *   URL изображения и alt-текст.
   */
  private function image(NodeInterface $node, string $title): array {
    $url = '';
    $alt = '';
    if (!$node->hasField('field_image') || $node->get('field_image')->isEmpty()) {
      return [$url, $alt];
    }

    $field = $node->get('field_image');
    $file = $field->entity;
    if ($file instanceof FileInterface) {
      try {
        $url = $this->fileUrlGenerator->generateString($file->getFileUri());
      }
      catch (\Throwable) {
        $url = '';
      }
    }
    $alt = trim((string) ($field->alt ?? ''));
    if ($url !== '' && $alt === '') {
      $alt = $title;
    }

    return [$url, $alt];
  }

}
