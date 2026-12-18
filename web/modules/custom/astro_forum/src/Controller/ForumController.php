<?php

declare(strict_types=1);

namespace Drupal\astro_forum\Controller;

use Drupal\astro_forum\Form\TopicMoveForm;
use Drupal\astro_forum\Service\ForumManager;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\Pager\PagerManagerInterface;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\TermInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Страницы форума: главная, форум, поиск и перенос темы.
 */
final class ForumController extends ControllerBase {

  /**
   * Конструктор.
   */
  public function __construct(
    private readonly ForumManager $manager,
    private readonly FormBuilderInterface $forumFormBuilder,
    private readonly PagerManagerInterface $pagerManager,
    private readonly RequestStack $requestStack,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('astro_forum.manager'),
      $container->get('form_builder'),
      $container->get('pager.manager'),
      $container->get('request_stack'),
    );
  }

  /**
   * Главная страница форума (/forum).
   */
  public function index(): array {
    $data = $this->manager->getIndexData();

    return [
      '#theme' => 'astro_forum_index',
      '#categories' => $data['categories'],
      '#stats' => $data['stats'],
      '#latest_topics' => $data['latest_topics'],
      '#members' => $data['members'],
      '#guest' => $data['guest'],
      '#create_url' => $data['create_url'],
      '#login_url' => $data['login_url'],
      '#register_url' => $data['register_url'],
      '#rules_url' => $data['rules_url'],
      '#search_action' => $data['search_action'],
      '#cache' => [
        'contexts' => ['user'],
        'max-age' => 0,
      ],
      '#attached' => ['library' => ['astro_forum/forum']],
    ];
  }

  /**
   * Страница форума (/forum/forum/{tid}).
   */
  public function forum(TermInterface $tid): array {
    if (!$this->manager->isForum($tid)) {
      throw new NotFoundHttpException();
    }
    $sort = (string) ($this->requestStack->getCurrentRequest()?->query->get('sort', 'new') ?? 'new');
    if (!in_array($sort, ForumManager::SORTS, TRUE)) {
      $sort = 'new';
    }
    $perPage = 20;
    $data = $this->manager->getForumPageData($tid, $sort, $perPage);

    $sortLinks = [];
    $labels = ['new' => 'Новые', 'active' => 'Активные', 'popular' => 'Популярные'];
    $hints = [
      'new' => 'Сначала темы, созданные недавно.',
      'active' => 'Сначала темы, где недавно отвечали.',
      'popular' => 'Сначала темы с наибольшим числом просмотров.',
    ];
    foreach ($labels as $key => $label) {
      $options = $key === 'new' ? [] : ['query' => ['sort' => $key]];
      $sortLinks[] = [
        'key' => $key,
        'label' => $label,
        'url' => Url::fromRoute('astro_forum.forum', ['tid' => (int) $tid->id()], $options)->toString(),
        'active' => $sort === $key,
        'hint' => $hints[$key],
      ];
    }

    return [
      '#theme' => 'astro_forum_forum',
      '#forum' => $data['forum'],
      '#category' => $data['category'],
      '#topics' => $data['topics'],
      '#sort' => $data['sort'],
      '#sort_links' => $sortLinks,
      '#stats' => $data['stats'],
      '#members' => $data['members'],
      '#guest' => $data['guest'],
      '#create_url' => $data['create_url'],
      '#login_url' => $data['login_url'],
      '#register_url' => $data['register_url'],
      '#rules_url' => $data['rules_url'],
      '#search_action' => $data['search_action'],
      '#pager' => ['#type' => 'pager'],
      '#cache' => [
        'contexts' => ['user'],
        'max-age' => 0,
      ],
      '#attached' => ['library' => ['astro_forum/forum']],
    ];
  }

  /**
   * Поиск по форуму (/forum/search).
   */
  public function search(Request $request): array {
    $hasQuery = $request->query->has('q');
    $raw = $request->query->get('q', '');
    $q = is_string($raw) ? trim($raw) : '';
    $forumTid = (int) $request->query->get('forum', 0);
    $forum = $forumTid > 0 ? $this->manager->loadForum($forumTid) : NULL;
    $forumOptions = $this->manager->getForumOptions();

    $error = '';
    $prompt = FALSE;
    $matches = [];
    if (!$hasQuery && $q === '') {
      $prompt = TRUE;
    }
    elseif ($q === '') {
      $error = 'Введите слово или фразу для поиска.';
    }
    elseif (mb_strlen($q, 'UTF-8') < 2) {
      $error = 'Введите хотя бы 2 символа для поиска.';
    }
    else {
      $matches = $this->manager->searchTopics($q, $forum ? (int) $forum->id() : NULL);
    }

    $perPage = 20;
    $total = count($matches);
    $results = [];
    $pager = NULL;
    if ($total > 0) {
      $pagerObject = $this->pagerManager->createPager($total, $perPage);
      $page = (int) $pagerObject->getCurrentPage();
      $results = array_slice($matches, $page * $perPage, $perPage);
      $pager = ['#type' => 'pager'];
    }

    $query = [];
    if ($q !== '') {
      $query['q'] = $q;
    }
    if ($forum) {
      $query['forum'] = (int) $forum->id();
    }
    $clearQuery = [];
    if ($q !== '') {
      $clearQuery['q'] = $q;
    }

    return [
      '#theme' => 'astro_forum_search',
      '#q' => $q,
      '#forum' => $forum ? [
        'tid' => (int) $forum->id(),
        'title' => (string) $forum->label(),
        'url' => $this->manager->forumUrl((int) $forum->id()),
      ] : NULL,
      '#forum_options' => $forumOptions,
      '#results' => $results,
      '#total' => $total,
      '#error' => $error,
      '#prompt' => $prompt,
      '#pager' => $pager,
      '#search_action' => $this->manager->searchUrl(),
      '#reset_url' => $this->manager->searchUrl(),
      '#all_forums_url' => $this->manager->searchUrl($clearQuery),
      '#empty_query_url' => $this->manager->searchUrl($query),
      '#attached' => ['library' => ['astro_forum/forum']],
      '#cache' => [
        'contexts' => ['user', 'url.query_args'],
        'max-age' => 0,
      ],
    ];
  }

  /**
   * Страница переноса темы (/forum/topic/{node}/move).
   */
  public function move(NodeInterface $node): array {
    if ($node->bundle() !== ForumManager::BUNDLE) {
      throw new NotFoundHttpException();
    }
    $forum = NULL;
    if ($node->hasField(ForumManager::FIELD_FORUM) && !$node->get(ForumManager::FIELD_FORUM)->isEmpty()) {
      $term = $node->get(ForumManager::FIELD_FORUM)->entity;
      if ($term instanceof TermInterface && $this->manager->isForum($term)) {
        $forum = $term;
      }
    }
    $form = $this->forumFormBuilder->getForm(TopicMoveForm::class, $node);

    return [
      '#theme' => 'astro_forum_move',
      '#topic' => [
        'nid' => (int) $node->id(),
        'title' => (string) $node->label(),
        'url' => $node->toUrl('canonical')->toString(),
      ],
      '#current_forum' => $forum ? [
        'tid' => (int) $forum->id(),
        'title' => (string) $forum->label(),
      ] : NULL,
      '#form' => $form,
      '#cancel_url' => $node->toUrl('canonical')->toString(),
      '#attached' => ['library' => ['astro_forum/forum']],
      '#cache' => ['max-age' => 0],
    ];
  }

}
