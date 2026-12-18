<?php

declare(strict_types=1);

namespace Drupal\astro_public\Controller;

use Drupal\astro_public\LinkBuilder;
use Drupal\astro_public\PublicContentBuilder;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Страница «Магазин»: комплект и две книги, цены, статусы, ссылки в магазин.
 */
final class ShopController extends ControllerBase {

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
   * Собирает страницу «Магазин».
   */
  public function build(): array {
    $books = $this->content->books();
    $cards = [];
    foreach ($books as $index => $book) {
      $cards[] = $this->content->shopCard($book, $index + 1);
    }

    $package = $this->content->packageData($books);
    $page = $this->content->pageConfig('shop_page');
    $labels = $this->content->labels();
    $legal = $this->content->legalLinks();
    $empty = $this->content->shopEmpty();

    $steps = [];
    $rawSteps = $page['steps'] ?? [];
    if (is_array($rawSteps)) {
      foreach ($rawSteps as $step) {
        if (!is_array($step)) {
          continue;
        }
        $title = trim((string) ($step['title'] ?? ''));
        $text = trim((string) ($step['text'] ?? ''));
        if ($title !== '' || $text !== '') {
          $steps[] = ['title' => $title, 'text' => $text];
        }
      }
    }

    $faq = [];
    $rawFaq = $page['faq'] ?? [];
    if (is_array($rawFaq)) {
      foreach ($rawFaq as $item) {
        if (!is_array($item)) {
          continue;
        }
        $question = trim((string) ($item['question'] ?? ''));
        $answer = trim((string) ($item['answer'] ?? ''));
        if ($question !== '' || $answer !== '') {
          $faq[] = ['question' => $question, 'answer' => $answer];
        }
      }
    }

    $noBooks = $empty['no_books'] ?? [];
    $noBooksTitle = trim((string) ($noBooks['title'] ?? ''));
    $noBooksText = trim((string) ($noBooks['text'] ?? ''));
    $noBooksLabel = trim((string) ($noBooks['action_label'] ?? ''));
    $noBooksUrl = trim((string) ($noBooks['action_url'] ?? ''));
    $noBooksAction = NULL;
    if ($noBooksLabel !== '') {
      $link = $this->links->resolve($noBooksUrl, NULL, TRUE);
      if ($link !== NULL) {
        $noBooksAction = $link + ['label' => $noBooksLabel];
      }
    }
    if ($noBooksAction === NULL) {
      $contacts = $this->links->aliasLink('/contacts');
      if ($contacts !== NULL) {
        $noBooksAction = $contacts + ['label' => (string) $this->t('Написать нам')];
      }
    }

    $contacts = $this->links->aliasLink('/contacts');
    if ($contacts !== NULL) {
      $contacts['label'] = (string) $this->t('Контакты');
    }

    return [
      '#theme' => 'astro_public_shop',
      '#books' => $cards,
      '#package' => $package,
      '#page' => $page,
      '#labels' => $labels,
      '#legal' => $legal,
      '#steps' => $steps,
      '#faq' => $faq,
      '#contacts' => $contacts,
      '#empty_books' => [
        'title' => $noBooksTitle !== '' ? $noBooksTitle : (string) $this->t('Книги скоро появятся'),
        'text' => $noBooksText,
        'action' => $noBooksAction,
      ],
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

}
