<?php

declare(strict_types=1);

namespace Drupal\astro_home\Controller;

use Drupal\astro_home\HomeBuilder;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Контроллер главной страницы /home (astro_home.front).
 *
 * Тонкая обёртка: данные собирает HomeBuilder, шаблон astro-home-front.html.twig
 * только раскладывает блоки. Кэш ограничен часом и сбрасывается при правке
 * настроек и узлов book/forum_topic/contest.
 */
final class HomeController extends ControllerBase {

  /**
   * Теги кэша главной: настройки и списки узлов трёх типов.
   */
  private const CACHE_TAGS = [
    'config:astro_home.settings',
    'node_list:forum_topic',
    'node_list:contest',
    'node_list:book',
  ];

  /**
   * Базовые контексты: ссылки зависят от сайта и языка интерфейса.
   */
  private const CACHE_CONTEXTS = [
    'url.site',
    'languages:language_interface',
  ];

  /**
   * Максимальное время жизни кэша главной в секундах.
   */
  private const CACHE_MAX_AGE = 3600;

  /**
   * Конструктор.
   */
  public function __construct(
    private readonly HomeBuilder $homeBuilder,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static($container->get('astro_home.builder'));
  }

  /**
   * Строит главную страницу из включённых блоков.
   *
   * @return array
   *   Render array шаблона astro_home_front с кэш-метаданными.
   */
  public function front(): array {
    $build = $this->homeBuilder->build();
    $blocks = $build['blocks'] ?? [];

    // Hero рисует h1, только если блок включён и у него есть заголовок.
    // Иначе шаблон добавит скрытый h1, чтобы страница не осталась без h1.
    $hasH1 = FALSE;
    foreach ($blocks as $block) {
      if (($block['type'] ?? '') === 'hero' && ($block['data']['title'] ?? '') !== '') {
        $hasH1 = TRUE;
        break;
      }
    }

    return [
      '#theme' => 'astro_home_front',
      '#blocks' => $blocks,
      '#has_h1' => $hasH1,
      '#cache' => [
        'tags' => Cache::mergeTags(self::CACHE_TAGS, $build['cache_tags'] ?? []),
        'contexts' => Cache::mergeContexts(self::CACHE_CONTEXTS, $build['cache_contexts'] ?? []),
        'max-age' => self::CACHE_MAX_AGE,
      ],
      '#attached' => [
        'library' => [
          // Классы .ast-front-* и .ast-front-hero/quiz/community живут в теме.
          'astro/frontpage',
          // Дополнения главной: сетка фич, растянутая ссылка темы, пустые
          // состояния и относительное время.
          'astro_home/home',
        ],
      ],
    ];
  }

}
