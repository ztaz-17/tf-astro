<?php

declare(strict_types=1);

namespace Drupal\astro_public\Controller;

use Drupal\astro_public\LinkBuilder;
use Drupal\astro_public\PublicContentBuilder;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Страница «Читать»: отрывки и аннотации книг, цитаты, ссылки на покупку.
 */
final class ReadController extends ControllerBase {

  public function __construct(
    private readonly ConfigFactoryInterface $configFactoryService,
    private readonly PublicContentBuilder $content,
    private readonly LinkBuilder $links,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('config.factory'),
      $container->get('astro_public.content'),
      $container->get('astro_public.links'),
    );
  }

  /**
   * Собирает страницу «Читать».
   */
  public function build(): array {
    $config = $this->configFactoryService->get('astro_public.settings');
    $page = $this->content->pageConfig('read_page');
    $empty = $this->content->readEmpty();
    $cardLabels = $page['card_labels'] ?? [];
    $cardLabels = is_array($cardLabels) ? $cardLabels : [];

    $books = [];
    foreach ($this->content->books() as $index => $book) {
      $books[] = $this->content->readItem($book, $index + 1);
    }

    // Абсолютный URL страницы нужен для шаринга цитат (якоря #quote-N).
    $baseUrl = '';
    try {
      $baseUrl = Url::fromRoute('<current>', [], ['absolute' => TRUE])->toString();
    }
    catch (\Throwable) {
      $baseUrl = '';
    }

    $quoteTitle = trim((string) ($page['quote_share_title'] ?? ''));
    if ($quoteTitle === '') {
      $quoteTitle = (string) $this->t('Цитата из материалов «Астровитянки»');
    }
    $shareLabel = trim((string) ($cardLabels['share'] ?? ''));
    if ($shareLabel === '') {
      $shareLabel = (string) $this->t('Поделиться');
    }

    $quotes = [];
    $rawQuotes = $config->get('read_quotes');
    if (is_array($rawQuotes)) {
      $number = 0;
      foreach ($rawQuotes as $row) {
        if (!is_array($row)) {
          continue;
        }
        $text = trim((string) ($row['text'] ?? ''));
        if ($text === '') {
          continue;
        }
        $source = trim((string) ($row['source'] ?? ''));
        $number++;
        $quotes[] = [
          'number' => $number,
          'id' => 'quote-' . $number,
          'text' => $text,
          'source' => $source,
          'share_title' => $quoteTitle,
          'share_label' => $shareLabel,
          'share_text' => $source !== '' ? '«' . $text . '» - ' . $source : '«' . $text . '»',
          'share_url' => $baseUrl !== '' ? $baseUrl . '#quote-' . $number : '',
        ];
      }
    }

    $ctaLabel = trim((string) $config->get('read_cta_label'));
    if ($ctaLabel === '') {
      $ctaLabel = (string) $this->t('Перейти в магазин');
    }
    $allLabel = trim((string) ($page['cta_all_label'] ?? ''));
    if ($allLabel === '') {
      $allLabel = (string) $this->t('Все издания');
    }
    $shopLink = $this->links->routeLink('astro_public.shop', [], [], '/shop');
    $allLink = $this->links->routeLink('astro_public.shop', [], ['fragment' => 'izdaniya'], '/shop');
    $cta = [
      'label' => $ctaLabel,
      'url' => $shopLink['url'] ?? NULL,
      'all_label' => $allLabel,
      'all_url' => $allLink['url'] ?? NULL,
    ];

    $quotesEmpty = $this->emptyState($empty['quotes'] ?? [], '/universe');
    $booksEmpty = $this->emptyState($empty['books'] ?? [], '/shop');

    $intro = trim((string) $config->get('read_intro'));
    $shareTitle = trim((string) ($page['title'] ?? ''));
    if ($shareTitle === '') {
      $shareTitle = (string) $this->t('Читать');
    }

    return [
      '#theme' => 'astro_public_read',
      '#books' => $books,
      '#quotes' => $quotes,
      '#intro' => $intro,
      '#page' => $page,
      '#card_labels' => $cardLabels,
      '#cta' => $cta,
      '#quotes_empty' => $quotesEmpty,
      '#books_empty' => $booksEmpty,
      '#share_title' => $shareTitle,
      '#cache' => [
        'tags' => [
          'config:astro_public.settings',
          'node_list:book',
          'node_list:page',
          'route_match',
        ],
        'contexts' => ['url.site', 'user.permissions'],
      ],
    ];
  }

  /**
   * Готовит пустое состояние с кнопкой.
   *
   * @param array<string, mixed> $state
   *   Данные пустого состояния из read_empty.
   * @param string $fallbackUrl
   *   Путь кнопки, если он не задан в настройках.
   *
   * @return array<string, mixed>
   *   Заголовок, текст, подпись и ссылка кнопки.
   */
  private function emptyState(array $state, string $fallbackUrl): array {
    $title = trim((string) ($state['title'] ?? ''));
    $text = trim((string) ($state['text'] ?? ''));
    $label = trim((string) ($state['action_label'] ?? ''));
    $url = trim((string) ($state['action_url'] ?? ''));
    if ($url === '') {
      $url = $fallbackUrl;
    }

    $action = NULL;
    if ($label !== '') {
      $link = $this->links->resolve($url, NULL, FALSE);
      if ($link !== NULL) {
        $action = $link + ['label' => $label];
      }
    }

    return [
      'title' => $title !== '' ? $title : (string) $this->t('Пока пусто'),
      'text' => $text,
      'action' => $action,
    ];
  }

}
