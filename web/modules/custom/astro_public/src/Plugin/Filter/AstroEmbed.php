<?php

declare(strict_types=1);

namespace Drupal\astro_public\Plugin\Filter;

use Drupal\Component\Utility\Html;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Render\BubbleableMetadata;
use Drupal\Core\Render\RenderContext;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\Security\TrustedCallbackInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\filter\Attribute\Filter;
use Drupal\filter\FilterProcessResult;
use Drupal\filter\Plugin\FilterBase;
use Drupal\filter\Plugin\FilterInterface;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Встраивает опубликованный опрос, конкурс или квиз коротким кодом.
 *
 * Формат: [astro_embed type="poll|contest|quiz" id="31"]. Атрибуты можно
 * писать в любом порядке, допускаются одинарные кавычки и лишние пробелы.
 * Код внутри <code> и <pre> не обрабатывается. Если материал не найден,
 * не опубликован или недоступен, вместо него выводится короткая заглушка,
 * а страница продолжает работать.
 *
 * Фильтр должен подключаться после filter_html (вес 100), иначе
 * сгенерированная разметка встроенного узла будет вырезана ограничителем
 * HTML. В помощь формата (описание и tips) входит пример кода.
 */
#[Filter(
  id: 'astro_embed',
  title: new TranslatableMarkup('Встраивание опроса, конкурса или квиза'),
  description: new TranslatableMarkup('Вставляет опубликованный материал по короткому коду <code>[astro_embed type="poll" id="31"]</code>. Тип: <code>poll</code> (опрос), <code>contest</code> (конкурс), <code>quiz</code> (квиз); <code>id</code> - ID опубликованного материала. Код должен стоять отдельным абзацем. Фильтр должен идти после ограничителя HTML (вес 100).'),
  type: FilterInterface::TYPE_TRANSFORM_IRREVERSIBLE,
  weight: 100,
)]
final class AstroEmbed extends FilterBase implements ContainerFactoryPluginInterface, TrustedCallbackInterface {

  /**
   * Типы встраивания: значение атрибута type => машинное имя типа узла.
   */
  private const TYPES = [
    'poll' => 'poll',
    'contest' => 'contest',
    'quiz' => 'quiz',
  ];

  /**
   * Шаблон короткого кода для поиска в тексте.
   */
  private const SHORTCODE_PATTERN = '/(\[astro_embed\b[^\]]*\])/i';

  /**
   * XPath текстовых узлов с коротким кодом вне <code>/<pre>/<script>/<style>.
   */
  private const XPATH_TEXT_NODES = '//text()[contains(translate(., "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz"), "[astro_embed") and not(ancestor::code) and not(ancestor::pre) and not(ancestor::script) and not(ancestor::style)]';

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly RendererInterface $renderer,
    private readonly LoggerChannelInterface $logger,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('entity_type.manager'),
      $container->get('renderer'),
      $container->get('logger.channel.astro_public'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function process($text, $langcode) {
    $result = new FilterProcessResult($text);
    if (!is_string($text) || stripos($text, '[astro_embed') === FALSE) {
      return $result;
    }

    try {
      $dom = Html::load($text);
      $xpath = new \DOMXPath($dom);
      $textNodes = $xpath->query(self::XPATH_TEXT_NODES);
      if ($textNodes === FALSE || $textNodes->length === 0) {
        return $result;
      }

      $embeds = 0;
      foreach (iterator_to_array($textNodes, FALSE) as $textNode) {
        if (!$textNode instanceof \DOMText) {
          continue;
        }
        $value = (string) $textNode->nodeValue;
        $parts = preg_split(self::SHORTCODE_PATTERN, $value, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (!is_array($parts) || count($parts) < 2) {
          continue;
        }

        $html = '';
        $replaced = FALSE;
        foreach ($parts as $index => $part) {
          if ($index % 2 === 0) {
            // Обычный текст экранируем: вставляем его в HTML-фрагмент.
            $html .= Html::escape($part);
            continue;
          }
          $replaced = TRUE;
          $html .= $this->renderShortcode($part, $result);
        }
        if (!$replaced) {
          continue;
        }
        $embeds++;

        // Если короткий код занимает весь абзац, заменяем абзац целиком:
        // блочная разметка встроенного узла не должна оказаться внутри <p>.
        $target = $textNode;
        $paragraph = $textNode->parentNode;
        if ($paragraph instanceof \DOMElement
          && strtolower($paragraph->tagName) === 'p'
          && preg_match('/^\s*(?:\[astro_embed\b[^\]]*\]\s*)+$/i', $value)
          && $this->isOnlyChild($paragraph, $textNode)) {
          $target = $paragraph;
        }
        $this->replaceNode($target, $html, $dom);
      }

      if ($embeds > 0) {
        $result->setProcessedText(Html::serialize($dom));
        $result->addAttachments(['library' => ['astro_public/embed']]);
      }
    }
    catch (\Throwable $e) {
      // Фильтр не должен ронять страницу: логируем и оставляем текст как есть.
      $this->logger->error('Ошибка обработки короткого кода встраивания: @message', ['@message' => $e->getMessage()]);
      return new FilterProcessResult($text);
    }

    return $result;
  }

  /**
   * {@inheritdoc}
   */
  public function tips($long = FALSE) {
    if ($long) {
      return $this->t('
        <p>Опрос, конкурс или квиз можно встроить прямо в текст страницы или новости коротким кодом:</p>
        <p><code>[astro_embed type="poll" id="31"]</code></p>
        <ul>
          <li><code>type</code> - тип материала: <code>poll</code> (опрос), <code>contest</code> (конкурс) или <code>quiz</code> (квиз);</li>
          <li><code>id</code> - числовой ID опубликованного материала (его видно в адресе <code>/node/31</code> или в списке материалов);</li>
          <li>атрибуты можно писать в любом порядке и в одинарных кавычках: <code>[astro_embed id=\'31\' type=\'poll\']</code>;</li>
          <li>код должен стоять отдельным абзацем; внутри <code>&lt;code&gt;</code> и <code>&lt;pre&gt;</code> он не срабатывает;</li>
          <li>показывается только опубликованный материал; если его нет или он снят с публикации, вместо кода появится короткая заглушка.</li>
        </ul>
        <p>Фильтр должен быть включён в формате текста и стоять после ограничителя HTML (вес 100).</p>');
    }

    return $this->t('Встраивание опроса, конкурса или квиза: <code>[astro_embed type="poll" id="31"]</code>. Тип: poll, contest или quiz; id - ID опубликованного материала. Код должен стоять отдельным абзацем.');
  }

  /**
   * {@inheritdoc}
   */
  public static function trustedCallbacks(): array {
    return ['disableContextualLinks'];
  }

  /**
   * Убирает контекстные ссылки у встроенного узла.
   */
  public static function disableContextualLinks(array $build): array {
    unset($build['#contextual_links']);
    return $build;
  }

  /**
   * Рендерит один короткий код.
   *
   * @param string $shortcode
   *   Код целиком, например [astro_embed type="poll" id="31"].
   * @param \Drupal\filter\FilterProcessResult $result
   *   Результат фильтра, в который добавляются кэш-теги и вложения.
   *
   * @return string
   *   HTML встроенного узла или заглушка.
   */
  private function renderShortcode(string $shortcode, FilterProcessResult $result): string {
    $attributes = $this->parseAttributes($shortcode);
    $type = strtolower(trim((string) ($attributes['type'] ?? '')));
    $id = trim((string) ($attributes['id'] ?? ''));

    if (!isset(self::TYPES[$type]) || !preg_match('/^\d+$/', $id) || (int) $id <= 0) {
      $this->logger->notice('Короткий код встраивания с некорректными атрибутами: @code', ['@code' => $shortcode]);
      return $this->placeholder();
    }

    $nid = (int) $id;
    $bundle = self::TYPES[$type];
    $node = $this->entityTypeManager->getStorage('node')->load($nid);

    if (!$node instanceof NodeInterface || $node->bundle() !== $bundle || !$node->isPublished()) {
      // Узел могли ещё не создать или снять с публикации: пусть страница
      // пересоберётся, когда материал появится или изменится.
      $result->addCacheTags(['node_list:' . $bundle, 'node:' . $nid]);
      $this->logger->notice('Короткий код встраивания: опубликованный материал @nid типа @type не найден.', [
        '@nid' => $nid,
        '@type' => $bundle,
      ]);
      return $this->placeholder();
    }

    $access = $node->access('view', NULL, TRUE);
    $result->addCacheableDependency($access);
    if (!$access->isAllowed()) {
      return $this->placeholder();
    }

    $view = $this->entityTypeManager->getViewBuilder('node')->view($node, 'full');
    // Встроенный узел не кэшируется отдельно: кэшем управляет страница-хозяин.
    unset($view['#cache']['keys']);
    $view['#access'] = $access;
    $view['#pre_render'][] = [static::class, 'disableContextualLinks'];
    $cacheTags = array_values(array_unique(array_merge(
      $view['#cache']['tags'] ?? [],
      $node->getCacheTags(),
      ['node_list:' . $node->bundle()],
    )));
    $view['#cache']['tags'] = $cacheTags;
    // Теги узла важны и для кэша страницы-хозяина: если встроенный материал
    // изменят или снимут с публикации, отфильтрованный текст пересоберётся.
    $result->addCacheTags($cacheTags);

    $build = [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['ast-embed', 'ast-embed--' . $type],
      ],
      'content' => $view,
    ];

    try {
      // Рендерим в изолированном контексте и переносим метаданные на
      // результат фильтра: иначе они не попадут в кэш страницы-хозяина.
      $markup = $this->renderer->executeInRenderContext(new RenderContext(), function () use (&$build) {
        return $this->renderer->render($build);
      });
    }
    catch (\Throwable $e) {
      $this->logger->error('Не удалось отрендерить встроенный материал @nid: @message', [
        '@nid' => $nid,
        '@message' => $e->getMessage(),
      ]);
      $result->addCacheTags(['node:' . $nid]);
      return $this->placeholder();
    }

    $result->addCacheableDependency(BubbleableMetadata::createFromRenderArray($build));

    return (string) $markup;
  }

  /**
   * Разбирает атрибуты короткого кода.
   *
   * @return array<string, string>
   *   Атрибуты в нижнем регистре: имя => значение.
   */
  private function parseAttributes(string $shortcode): array {
    $inner = trim($shortcode);
    $inner = preg_replace('/^\[astro_embed\b/i', '', $inner) ?? $inner;
    $inner = preg_replace('/\]$/', '', $inner) ?? $inner;
    // На случай, если кавычки в тексте пришли HTML-сущностями.
    $inner = html_entity_decode($inner, ENT_QUOTES | ENT_HTML5, 'UTF-8');

    $attributes = [];
    if (preg_match_all('/([a-zA-Z_][a-zA-Z0-9_-]*)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\']+))/', $inner, $matches, PREG_SET_ORDER)) {
      foreach ($matches as $match) {
        $name = strtolower($match[1]);
        $value = $match[2] ?? '';
        if ($value === '' && isset($match[3]) && $match[3] !== '') {
          $value = $match[3];
        }
        if ($value === '' && isset($match[4])) {
          $value = $match[4];
        }
        $attributes[$name] = $value;
      }
    }

    return $attributes;
  }

  /**
   * Заглушка для недоступного или некорректного встраивания.
   */
  private function placeholder(): string {
    return '<div class="ast-embed ast-embed--unavailable" role="note">' . Html::escape((string) $this->t('Встроенный блок недоступен.')) . '</div>';
  }

  /**
   * Проверяет, что у абзаца нет других значимых детей, кроме текстового узла.
   */
  private function isOnlyChild(\DOMElement $paragraph, \DOMText $textNode): bool {
    foreach ($paragraph->childNodes as $child) {
      if ($child === $textNode) {
        continue;
      }
      if ($child instanceof \DOMText && trim((string) $child->nodeValue) === '') {
        continue;
      }
      return FALSE;
    }
    return TRUE;
  }

  /**
   * Заменяет DOM-узел HTML-фрагментом.
   */
  private function replaceNode(\DOMNode $target, string $html, \DOMDocument $document): void {
    $parent = $target->parentNode;
    if ($parent === NULL) {
      return;
    }

    $fragment = Html::load($html);
    $body = $fragment->getElementsByTagName('body')->item(0);
    if ($body === NULL) {
      return;
    }

    foreach (iterator_to_array($body->childNodes) as $child) {
      $imported = $document->importNode($child, TRUE);
      $parent->insertBefore($imported, $target);
    }
    $parent->removeChild($target);
  }

}
