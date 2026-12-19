<?php

namespace Drupal\astro\Hook;

use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;

/**
 * Hook implementations for astro.
 */
class AstroHooks {

  /**
   * Punycode-домен сайта, который Drupal получает в Host.
   */
  private const PUNYCODE_HOST = 'xn--80aafykrepike0n.xn--p1ai';

  /**
   * Читабельный домен для публичных ссылок.
   */
  private const READABLE_HOST = 'астровитянка.рф';

  /**
   * Слоганы уровней космического паспорта (ключ - название звания).
   *
   * Названия званий приходят из настроек astro_points.settings.levels.
   */
  private const LEVEL_SLOGANS = [
    'Кадет' => 'Первый выход на орбиту',
    'Юнга' => 'Уже не пассажир, ещё не капитан',
    'Штурман' => 'Прокладываешь курс другим',
    'Астронавигатор' => 'Читаешь космос как открытую книгу',
    'Легенда' => 'Твоя орбита стала ориентиром',
  ];

  /**
   * Состояния звания в маршруте значков: подпись и модификатор бейджа.
   */
  private const LEVEL_STATES = [
    'passed' => [
      'label' => 'Пройдено',
      'badge' => 'ast-badge--info',
    ],
    'current' => [
      'label' => 'Сейчас',
      'badge' => 'ast-badge--gold',
    ],
    'locked' => [
      'label' => 'Впереди',
      'badge' => 'ast-badge--neutral',
    ],
  ];

  /**
   * Запасное основное меню, если меню main ещё не наполнено.
   *
   * Пути внутренние: итоговые URL собираются через Url API с учётом /tf/.
   */
  private const MAIN_NAV_FALLBACK = [
    ['title' => 'Книга', 'path' => '/book/astrovityanka-kosmicheskiy-maugli'],
    ['title' => 'Вселенная', 'path' => '/universe'],
    ['title' => 'Читать', 'path' => '/read'],
    ['title' => 'Автор', 'path' => '/author/nik-gorkavyy'],
    ['title' => 'Сообщество', 'path' => '/forum'],
    ['title' => 'Конкурсы', 'path' => '/contests'],
    ['title' => 'Магазин', 'path' => '/shop'],
  ];

  /**
   * Ссылки футера: разделы сайта.
   */
  private const FOOTER_SECTIONS = [
    ['title' => 'Книга', 'path' => '/book/astrovityanka-kosmicheskiy-maugli'],
    ['title' => 'Вселенная', 'path' => '/universe'],
    ['title' => 'Читать', 'path' => '/read'],
    ['title' => 'Автор', 'path' => '/author/nik-gorkavyy'],
    ['title' => 'Сообщество', 'path' => '/forum'],
    ['title' => 'Конкурсы', 'path' => '/contests'],
    ['title' => 'Магазин', 'path' => '/shop'],
  ];

  /**
   * Ссылки футера: помощь и документы.
   */
  private const FOOTER_HELP = [
    ['title' => 'Помощь', 'path' => '/help'],
    ['title' => 'Правила сообщества', 'path' => '/rules'],
    ['title' => 'Пользовательское соглашение', 'path' => '/terms'],
    ['title' => 'Политика конфиденциальности', 'path' => '/privacy'],
    ['title' => 'Оферта', 'path' => '/offer'],
    ['title' => 'Контакты', 'path' => '/contacts'],
  ];

  /**
   * Ссылки футера: нижняя юридическая строка.
   */
  private const FOOTER_LEGAL = [
    ['title' => 'Политика конфиденциальности', 'path' => '/privacy'],
    ['title' => 'Правила сообщества', 'path' => '/rules'],
    ['title' => 'Пользовательское соглашение', 'path' => '/terms'],
    ['title' => 'Оферта', 'path' => '/offer'],
    ['title' => 'Контакты', 'path' => '/contacts'],
  ];

  /**
   * Алиасы страниц помощи и правовых документов.
   */
  private const HELP_ALIASES = [
    '/help',
    '/privacy',
    '/rules',
    '/terms',
    '/offer',
    '/contacts',
  ];

  /**
   * Заголовки страниц помощи и правовых документов (страховка, если алиас
   * ещё не тот, что в контракте).
   */
  private const HELP_TITLES = [
    'помощь',
    'правила сообщества',
    'политика конфиденциальности',
    'условия использования',
    'пользовательское соглашение',
    'оферта',
    'контакты',
  ];

  /**
   * TRUE, если пункты меню main получены из дерева меню, а не из запасного
   * статичного списка. Нужно шаблону, чтобы решить, можно ли показывать блок
   * из primary_menu (в Drupal 11.5 он приходит lazy-builder плейсхолдером).
   */
  private bool $menuFromTree = FALSE;

  /**
   * Implements hook_preprocess_image_widget().
   */
  #[Hook('preprocess_image_widget')]
  public function preprocessImageWidget(array &$variables): void {
    $data = &$variables['data'];
    // This prevents image widget templates from rendering preview container
    // HTML to users that do not have permission to access these previews.
    // @todo revisit in https://drupal.org/node/953034
    // @todo revisit in https://drupal.org/node/3114318
    if (isset($data['preview']['#access']) && $data['preview']['#access'] === FALSE) {
      unset($data['preview']);
    }
  }

  /**
   * Implements hook_preprocess_page().
   */
  #[Hook('preprocess_page')]
  public function preprocessPage(array &$variables): void {
    // Канонические ссылки собираются в render-массиве контента, поэтому
    // чиним их здесь, а не в page_attachments_alter().
    if (isset($variables['page']) && is_array($variables['page'])) {
      $this->rewriteCanonicalInRenderArray($variables['page']);
    }

    $route_name = '';
    try {
      $route_name = (string) (\Drupal::routeMatch()->getRouteName() ?? '');
    }
    catch (\Throwable) {
      $route_name = '';
    }

    // Космический паспорт рисует h1 сам (user.html.twig). На странице профиля
    // системный блок заголовка не выводим, чтобы не было двух h1. На формах
    // пользователя (edit, cancel, переводы) и остальных маршрутах page_title
    // остаётся: шаблон user.html.twig там не участвует.
    if ($route_name === 'entity.user.canonical') {
      unset($variables['page']['content']['astro_page_title']);
    }

    $status = $this->detectErrorStatus();
    // Запасные источники статуса: если status/exception окажутся в переменных
    // страницы, тоже покажем брендированную ошибку.
    if ($status === 0 && isset($variables['status']) && is_numeric($variables['status']) && (int) $variables['status'] >= 400) {
      $status = (int) $variables['status'];
    }
    if ($status === 0 && isset($variables['exception']) && is_object($variables['exception']) && method_exists($variables['exception'], 'getStatusCode')) {
      $code = (int) $variables['exception']->getStatusCode();
      if ($code >= 400) {
        $status = $code;
      }
    }

    $is_error = $status > 0;
    $is_home = $route_name === 'astro_home.front';

    $variables['astro_is_home'] = $is_home;
    $variables['astro_error'] = $is_error ? $this->buildErrorContent($status) : NULL;

    if ($is_home) {
      // Главная (astro_home.front) рисует h1 в hero модуля: системный
      // заголовок из content-региона убираем.
      unset($variables['page']['content']['astro_page_title']);
    }

    if ($is_error) {
      // Ошибку рисует page.html.twig: системный контент и крошки не дублируем.
      $variables['page']['content'] = [];
      $variables['page']['breadcrumb'] = [];
      $variables['astro_breadcrumbs'] = [];
    }
    else {
      $variables['astro_breadcrumbs'] = $this->buildBreadcrumbs($variables, $route_name);
    }

    $account = \Drupal::currentUser();
    $logged_in = $account->isAuthenticated();
    $uid = (int) $account->id();
    $variables['logged_in'] = $logged_in;

    $unread_count = $this->resolveUnreadCount($variables, $logged_in, $uid);
    $variables['unread_notifications_count'] = $unread_count;
    $variables['astro_unread_count'] = $unread_count;
    $variables['astro_unread_badge'] = $unread_count > 99 ? '99+' : (string) $unread_count;

    $search_url = $this->searchUrl();
    $notifications_url = $this->notificationsUrl($logged_in, $uid);
    $variables['notifications_url'] = $notifications_url;
    $variables['astro_notifications_label'] = $this->notificationsLabel($logged_in, $unread_count);

    $variables['astro_urls'] = [
      'front' => $this->routeUrl('<front>', [], '/'),
      'search' => $search_url,
      'shop' => $this->resolveInternal('/shop'),
      'login' => $this->routeUrl('user.login', [], '/user/login'),
      'profile' => $this->routeUrl('user.page', [], '/user'),
      'notifications' => $notifications_url,
    ];

    $variables['astro_nav'] = $this->buildMenuItems();
    // Источник меню: menu = дерево main (можно выводить блок из primary_menu),
    // fallback = статичный список (блок main-menu пуст, показываем запасной).
    $variables['astro_menu_source'] = $this->menuFromTree ? 'menu' : 'fallback';
    $variables['astro_footer'] = $this->buildFooterLinks();
  }

  /**
   * Implements hook_preprocess_html().
   *
   * Чиним <title>: на главной metatag оставлял пустой заголовок
   * («| Астровитянка»), а на брендированных ошибках нужен
   * «Ошибка 404 | Астровитянка».
   */
  #[Hook('preprocess_html')]
  public function preprocessHtml(array &$variables): void {
    if (isset($variables['page']) && is_array($variables['page'])) {
      $this->rewriteCanonicalInRenderArray($variables['page']);
    }

    $site_name = $this->siteName();
    $status = $this->detectErrorStatus();
    $route_name = '';
    try {
      $route_name = (string) (\Drupal::routeMatch()->getRouteName() ?? '');
    }
    catch (\Throwable) {
      $route_name = '';
    }

    $is_front = array_key_exists('root_path', $variables) && $variables['root_path'] === FALSE;
    $is_home = $route_name === 'astro_home.front' || $is_front;
    $variables['astro_is_error'] = $status > 0;
    $variables['astro_is_home'] = $is_home && $status === 0;

    if ($status > 0) {
      $variables['head_title'] = [
        'title' => 'Ошибка ' . $status,
        'name' => $site_name,
      ];
      return;
    }

    if ($is_home) {
      $variables['head_title'] = [
        'title' => $site_name . ' — книги, вселенная и сообщество',
      ];
      return;
    }

    $head_title = $variables['head_title'] ?? [];
    if (is_array($head_title)) {
      $raw_title = isset($head_title['title']) ? (string) $head_title['title'] : '';
      $title = $this->cleanTitlePart($raw_title);
      if ($title === '') {
        $candidate = $this->resolvePageTitle($variables);
        if ($candidate === '') {
          $candidate = $site_name;
        }
        $title = $candidate;
      }
      if ($title !== $raw_title || !isset($head_title['title'])) {
        $head_title['title'] = $title;
      }
      if (isset($head_title['name']) && $this->cleanTitlePart((string) $head_title['name']) === $title) {
        unset($head_title['name']);
      }
      $variables['head_title'] = $head_title;
    }
    else {
      $title = $this->cleanTitlePart((string) $head_title);
      $variables['head_title'] = ['title' => $title !== '' ? $title : $site_name];
    }
  }

  /**
   * Implements hook_page_attachments_alter().
   *
   * Канонические ссылки сущностей Drupal строит от Host запроса, а браузер
   * присылает punycode-домен. Для публичных ссылок показываем читабельный
   * домен «астровитянка.рф».
   */
  #[Hook('page_attachments_alter')]
  public function pageAttachmentsAlter(array &$attachments): void {
    if (empty($attachments['#attached']['html_head_link']) || !is_array($attachments['#attached']['html_head_link'])) {
      return;
    }
    foreach ($attachments['#attached']['html_head_link'] as $key => $link) {
      $attributes = $link[0] ?? NULL;
      if (!is_array($attributes) || empty($attributes['href'])) {
        continue;
      }
      $rel = (string) ($attributes['rel'] ?? '');
      if ($rel === 'canonical' || $rel === 'shortlink') {
        $attachments['#attached']['html_head_link'][$key][0]['href'] = $this->readableUrl((string) $attributes['href']);
      }
    }
  }

  /**
   * Рекурсивно заменяет punycode-домен в canonical/shortlink контента.
   */
  private function rewriteCanonicalInRenderArray(array &$element): void {
    if (!empty($element['#attached']['html_head_link']) && is_array($element['#attached']['html_head_link'])) {
      foreach ($element['#attached']['html_head_link'] as $key => $link) {
        $attributes = $link[0] ?? NULL;
        if (!is_array($attributes) || empty($attributes['href'])) {
          continue;
        }
        $rel = (string) ($attributes['rel'] ?? '');
        if ($rel === 'canonical' || $rel === 'shortlink') {
          $element['#attached']['html_head_link'][$key][0]['href'] = $this->readableUrl((string) $attributes['href']);
        }
      }
    }
    foreach ($element as $key => &$child) {
      if ($key === '#attached' || !is_array($child)) {
        continue;
      }
      $this->rewriteCanonicalInRenderArray($child);
    }
    unset($child);
  }

  /**
   * Заменяет punycode-домен на читабельный в абсолютной ссылке.
   */
  private function readableUrl(string $url): string {
    if ($url === '') {
      return $url;
    }
    return str_replace(self::PUNYCODE_HOST, self::READABLE_HOST, $url);
  }

  /**
   * Определяет HTTP-статус брендированной страницы ошибки.
   *
   * Drupal рендерит 403/404/4xx через page.html.twig: подзапрос получает
   * маршрут system.403/system.404/system.4xx и параметр
   * _exception_statuscode. Для кастомной страницы ошибки (system.site.page.*)
   * остаётся только параметр, поэтому проверяем его первым.
   */
  private function detectErrorStatus(): int {
    try {
      $request = \Drupal::request();
      $raw = $request->query->get('_exception_statuscode');
      if (is_scalar($raw)) {
        $status = (int) $raw;
        if ($status >= 400 && $status < 600) {
          return $status;
        }
      }
      $route_name = (string) (\Drupal::routeMatch()->getRouteName() ?? '');
      $map = [
        'system.400' => 400,
        'system.401' => 401,
        'system.403' => 403,
        'system.404' => 404,
        'system.4xx' => 400,
        'system.500' => 500,
      ];
      if (isset($map[$route_name])) {
        return $map[$route_name];
      }
    }
    catch (\Throwable) {
      // Роутер или запрос недоступны: покажем обычную страницу.
    }
    return 0;
  }

  /**
   * Содержимое брендированной страницы ошибки.
   *
   * @param int $status
   *   HTTP-статус (401, 403, 404, 500 или другой 4xx/5xx).
   *
   * @return array
   *   Данные для .ast-error: status, eyebrow, title, text, actions, link.
   */
  private function buildErrorContent(int $status): array {
    $logged_in = \Drupal::currentUser()->isAuthenticated();
    $home = $this->routeUrl('<front>', [], '/');
    $search = $this->searchUrl();

    $guest_actions = [
      ['label' => 'Войти', 'url' => $this->routeUrl('user.login', [], '/user/login'), 'style' => 'light'],
      ['label' => 'На главную', 'url' => $home, 'style' => 'secondary'],
    ];
    $member_actions = [
      ['label' => 'Мой паспорт', 'url' => $this->routeUrl('user.page', [], '/user'), 'style' => 'light'],
      ['label' => 'На главную', 'url' => $home, 'style' => 'secondary'],
    ];
    $not_found_actions = [
      ['label' => 'На главную', 'url' => $home, 'style' => 'light'],
      ['label' => 'Поиск по сайту', 'url' => $search, 'style' => 'secondary'],
    ];

    switch ($status) {
      case 401:
        return [
          'status' => $status,
          'eyebrow' => 'Нужен вход',
          'title' => 'Нужно войти',
          'text' => 'Эта страница доступна после входа. Войдите в аккаунт, чтобы продолжить, или вернитесь на главную.',
          'actions' => $logged_in ? $member_actions : $guest_actions,
          'link' => NULL,
        ];

      case 403:
        return [
          'status' => $status,
          'eyebrow' => 'Закрытая зона',
          'title' => 'Эта зона закрыта',
          'text' => $logged_in
            ? 'У вашего аккаунта пока нет доступа к этой странице. Загляните в свой космический паспорт или вернитесь на главную.'
            : 'Страница доступна только участникам сообщества. Войдите в аккаунт, чтобы продолжить, или вернитесь на главную.',
          'actions' => $logged_in ? $member_actions : $guest_actions,
          'link' => NULL,
        ];

      case 404:
        return [
          'status' => $status,
          'eyebrow' => 'Потерянный маршрут',
          'title' => 'Страница не найдена',
          'text' => 'Такой страницы нет или она переехала. Начните с главной, поищите по сайту или откройте карту вселенной.',
          'actions' => $not_found_actions,
          'link' => [
            'label' => 'Открыть вселенную',
            'url' => $this->resolveInternal('/universe'),
          ],
        ];

      case 500:
        return [
          'status' => $status,
          'eyebrow' => 'Неполадка на борту',
          'title' => 'Сбой на станции',
          'text' => 'Мы уже чиним. Попробуйте обновить страницу через пару минут или вернитесь на главную.',
          'actions' => [
            ['label' => 'Попробовать снова', 'url' => $this->currentRequestUrl(), 'style' => 'light'],
            ['label' => 'На главную', 'url' => $home, 'style' => 'secondary'],
          ],
          'link' => NULL,
        ];

      default:
        return [
          'status' => $status,
          'eyebrow' => 'Ошибка запроса',
          'title' => 'Запрос не получился',
          'text' => 'Сервер не смог обработать запрос. Проверьте адрес или вернитесь на главную.',
          'actions' => $not_found_actions,
          'link' => NULL,
        ];
    }
  }

  /**
   * Собирает хлебные крошки для публичных страниц.
   *
   * Ядровый PathBasedBreadcrumbBuilder не показывает текущую страницу и на
   * /book, /universe, /read, /shop даёт только «Главная», поэтому трейлы
   * строим сами: Главная / раздел / текущий заголовок. Последний пункт без
   * ссылки. На главной, ошибках и админ-маршрутах возвращаем пустой массив:
   * там работает штатный блок breadcrumb (или крошек нет).
   *
   * @param array $variables
   *   Переменные страницы.
   * @param string $route_name
   *   Имя текущего маршрута.
   *
   * @return array<int, array{text: string, url: string|null}>
   *   Пункты трейла.
   */
  private function buildBreadcrumbs(array $variables, string $route_name): array {
    try {
      $is_front = !empty($variables['is_front']);
      if (!$is_front && $route_name !== 'astro_home.front') {
        try {
          $is_front = (bool) \Drupal::service('path.matcher')->isFrontPage();
        }
        catch (\Throwable) {
          $is_front = FALSE;
        }
      }
      if ($is_front || $route_name === 'astro_home.front' || $route_name === '<front>') {
        return [];
      }

      $route_match = \Drupal::routeMatch();
      $route_object = $route_match->getRouteObject();
      if ($route_object) {
        try {
          if (\Drupal::service('router.admin_context')->isAdminRoute($route_object)) {
            return [];
          }
        }
        catch (\Throwable) {
          // Проверка админ-маршрута не критична.
        }
      }

      $home = ['text' => 'Главная', 'url' => $this->routeUrl('<front>', [], '/')];

      if ($route_name === 'entity.node.canonical') {
        $node = $route_match->getParameter('node');
        if ($node instanceof NodeInterface) {
          return $this->buildNodeBreadcrumbs($node, $home);
        }
      }

      $route_sections = [
        'astro_universe.page' => 'Вселенная',
        'astro_public.read' => 'Читать',
        'astro_public.shop' => 'Магазин',
      ];
      if (isset($route_sections[$route_name])) {
        return [$home, ['text' => $route_sections[$route_name], 'url' => NULL]];
      }

      $view_sections = [
        'view.news.' => 'Новости',
        'view.events.' => 'Афиша',
        'view.contests.' => 'Конкурсы',
        'view.forum.' => 'Сообщество',
        'view.polls.' => 'Опросы',
        'view.rating.' => 'Рейтинг',
      ];
      foreach ($view_sections as $prefix => $section_title) {
        if (str_starts_with($route_name, $prefix)) {
          return [$home, ['text' => $section_title, 'url' => NULL]];
        }
      }

      $current_path = $this->currentPath();
      if (str_starts_with($route_name, 'search.') || $current_path === '/search' || str_starts_with($current_path, '/search/')) {
        return [$home, ['text' => 'Поиск', 'url' => NULL]];
      }

      $title = $this->resolvePageTitle($variables);
      if ($title !== '' && mb_strtolower($title) !== 'главная') {
        return [$home, ['text' => $title, 'url' => NULL]];
      }
    }
    catch (\Throwable $e) {
      \Drupal::logger('astro')->warning('Не удалось собрать хлебные крошки: @message', ['@message' => $e->getMessage()]);
    }
    return [];
  }

  /**
   * Трейл для материала (entity.node.canonical).
   *
   * @param \Drupal\node\NodeInterface $node
   *   Узел.
   * @param array{text: string, url: string|null} $home
   *   Пункт «Главная».
   *
   * @return array<int, array{text: string, url: string|null}>
   *   Пункты трейла.
   */
  private function buildNodeBreadcrumbs(NodeInterface $node, array $home): array {
    $type = $node->bundle();
    $label = trim((string) $node->label());
    if ($label === '') {
      $label = 'Материал';
    }

    if ($type === 'page') {
      $alias = $this->nodeAlias($node);
      $lower_label = mb_strtolower($label);
      // /help: по дизайну трейл «Главная / Помощь», даже если заголовок
      // страницы длиннее («Помощь и частые вопросы»).
      if ($alias === '/help' || $lower_label === 'помощь') {
        return [$home, ['text' => 'Помощь', 'url' => NULL]];
      }
      $is_help = in_array($alias, self::HELP_ALIASES, TRUE) || in_array($lower_label, self::HELP_TITLES, TRUE);
      if ($is_help) {
        return [
          $home,
          ['text' => 'Помощь', 'url' => $this->resolveInternal('/help')],
          ['text' => $label, 'url' => NULL],
        ];
      }
      return [$home, ['text' => $label, 'url' => NULL]];
    }

    $sections = [
      'book' => ['title' => 'Книга', 'path' => '/book/astrovityanka-kosmicheskiy-maugli'],
      'universe_point' => ['title' => 'Вселенная', 'path' => '/universe'],
      'author' => ['title' => 'Автор', 'path' => '/author/nik-gorkavyy'],
      'article' => ['title' => 'Новости', 'path' => '/news'],
      'event' => ['title' => 'Афиша', 'path' => '/afisha'],
      'contest' => ['title' => 'Конкурсы', 'path' => '/contests'],
      'contest_entry' => ['title' => 'Конкурсы', 'path' => '/contests'],
      'forum_topic' => ['title' => 'Сообщество', 'path' => '/forum'],
      'poll' => ['title' => 'Опросы', 'path' => '/polls'],
      'quiz' => ['title' => 'Квиз', 'path' => '/quiz/kto-ty-iz-astrovityanki'],
    ];

    if (isset($sections[$type])) {
      $section = $sections[$type];
      if (mb_strtolower($label) !== mb_strtolower($section['title'])) {
        return [
          $home,
          ['text' => $section['title'], 'url' => $this->resolveInternal($section['path'])],
          ['text' => $label, 'url' => NULL],
        ];
      }
      return [$home, ['text' => $label, 'url' => NULL]];
    }

    return [$home, ['text' => $label, 'url' => NULL]];
  }

  /**
   * Пункты основного меню для мобильной панели и запасной навигации.
   *
   * Берём дерево меню main (его же выводит блок в регионе primary_menu), а
   * если оно пустое - статичный список с реальными путями. Ссылки строятся
   * через URL API и учитывают base path (/tf/).
   *
   * @return array<int, array{title: string, url: string, active: bool}>
   *   Пункты меню.
   */
  private function buildMenuItems(): array {
    $items = [];
    $this->menuFromTree = FALSE;
    try {
      if (\Drupal::hasService('menu.link_tree')) {
        $menu_tree = \Drupal::menuTree();
        $parameters = $menu_tree->getCurrentRouteMenuTreeParameters('main');
        $parameters->onlyEnabledLinks();
        $parameters->setMaxDepth(1);
        $tree = $menu_tree->load('main', $parameters);
        $manipulators = [
          ['callable' => 'menu.default_tree_manipulators:checkAccess'],
          ['callable' => 'menu.default_tree_manipulators:generateIndexAndSort'],
        ];
        $tree = $menu_tree->transform($tree, $manipulators);
        foreach ($tree as $element) {
          if (isset($element->access) && $element->access instanceof AccessResultInterface && !$element->access->isAllowed()) {
            continue;
          }
          $link = $element->link ?? NULL;
          if (!$link) {
            continue;
          }
          $title = trim((string) $link->getTitle());
          if ($title === '') {
            continue;
          }
          try {
            $url = (string) $link->getUrlObject()->toString();
          }
          catch (\Throwable) {
            continue;
          }
          if ($url === '') {
            continue;
          }
          $items[] = [
            'title' => $title,
            'url' => $url,
            'active' => !empty($element->inActiveTrail),
          ];
        }
      }
    }
    catch (\Throwable $e) {
      \Drupal::logger('astro')->warning('Не удалось загрузить меню main: @message', ['@message' => $e->getMessage()]);
    }

    if ($items !== []) {
      $this->menuFromTree = TRUE;
      return $items;
    }

    foreach (self::MAIN_NAV_FALLBACK as $item) {
      $items[] = [
        'title' => $item['title'],
        'url' => $this->resolveInternal($item['path']),
        'active' => $this->isCurrentPath($item['path']),
      ];
    }
    return $items;
  }

  /**
   * Ссылки футера: разделы, помощь и юридическая строка.
   *
   * @return array{sections: array, help: array, legal: array}
   *   Группы ссылок с готовыми URL.
   */
  private function buildFooterLinks(): array {
    $build = function (array $links): array {
      $items = [];
      foreach ($links as $link) {
        $items[] = [
          'title' => $link['title'],
          'url' => $this->resolveInternal($link['path']),
        ];
      }
      return $items;
    };

    return [
      'sections' => $build(self::FOOTER_SECTIONS),
      'help' => $build(self::FOOTER_HELP),
      'legal' => $build(self::FOOTER_LEGAL),
    ];
  }

  /**
   * Число непрочитанных уведомлений текущего пользователя.
   *
   * Основной источник - переменная astro_notify; если модуль её не отдал,
   * спрашиваем сервис напрямую. Для гостей всегда 0.
   */
  private function resolveUnreadCount(array $variables, bool $logged_in, int $uid): int {
    $count = isset($variables['unread_notifications_count']) ? (int) $variables['unread_notifications_count'] : 0;
    if ($logged_in && $uid > 0 && !isset($variables['unread_notifications_count'])) {
      try {
        if (\Drupal::hasService('astro_notify.manager')) {
          $count = (int) \Drupal::service('astro_notify.manager')->getUnreadCount($uid);
        }
      }
      catch (\Throwable) {
        $count = 0;
      }
    }
    if (!$logged_in) {
      $count = 0;
    }
    return max(0, $count);
  }

  /**
   * Подпись колокольчика для скринридера.
   */
  private function notificationsLabel(bool $logged_in, int $count): string {
    if (!$logged_in) {
      return 'Войти, чтобы открыть уведомления';
    }
    if ($count <= 0) {
      return 'Уведомления';
    }
    if ($count > 99) {
      return 'Уведомления: 99+ непрочитанных';
    }
    return 'Уведомления: ' . $count . ' ' . $this->pluralize($count, 'непрочитанное', 'непрочитанных', 'непрочитанных');
  }

  /**
   * URL внутреннего пути с учётом base path.
   */
  private function resolveInternal(string $path): string {
    try {
      return (string) Url::fromUserInput($path)->toString();
    }
    catch (\Throwable) {
      return base_path() . ltrim($path, '/');
    }
  }

  /**
   * URL маршрута с запасным внутренним путём.
   */
  private function routeUrl(string $route_name, array $parameters = [], string $fallback = '/'): string {
    try {
      return (string) Url::fromRoute($route_name, $parameters)->toString();
    }
    catch (\Throwable) {
      return $this->resolveInternal($fallback);
    }
  }

  /**
   * URL страницы поиска /search/node.
   */
  private function searchUrl(): string {
    foreach (['search.view_node_search', 'search.view'] as $route_name) {
      try {
        return (string) Url::fromRoute($route_name)->toString();
      }
      catch (\Throwable) {
        // Пробуем следующий вариант или запасной путь.
      }
    }
    return $this->resolveInternal('/search/node');
  }

  /**
   * URL уведомлений: авторизованному - его центр, гостю - вход.
   */
  private function notificationsUrl(bool $logged_in, int $uid): string {
    if (!$logged_in) {
      return $this->routeUrl('user.login', [], '/user/login');
    }
    if ($uid > 0) {
      try {
        return (string) Url::fromRoute('astro_notify.notifications', ['user' => $uid])->toString();
      }
      catch (\Throwable) {
        // Модуль уведомлений может быть отключён.
      }
      return $this->resolveInternal('/user/' . $uid . '/notifications');
    }
    return $this->routeUrl('user.login', [], '/user/login');
  }

  /**
   * URL текущего запроса для кнопки «Попробовать снова».
   */
  private function currentRequestUrl(): string {
    try {
      $uri = (string) \Drupal::request()->getRequestUri();
      if ($uri !== '') {
        return $uri;
      }
    }
    catch (\Throwable) {
      // Ниже вернём главную.
    }
    return $this->resolveInternal('/');
  }

  /**
   * Текущий путь без base path, с ведущим слэшем и без замыкающего.
   */
  private function currentPath(): string {
    try {
      $path = (string) \Drupal::service('path.current')->getPath();
      $base = rtrim(base_path(), '/');
      if ($base !== '' && str_starts_with($path, $base . '/')) {
        $path = substr($path, strlen($base));
      }
      return '/' . trim($path, '/');
    }
    catch (\Throwable) {
      return '/';
    }
  }

  /**
   * Активен ли пункт запасного меню на текущем пути.
   */
  private function isCurrentPath(string $path): bool {
    $current = $this->currentPath();
    $target = '/' . trim($path, '/');
    if ($target === '/') {
      return $current === '/';
    }
    return $current === $target || str_starts_with($current, $target . '/');
  }

  /**
   * Алиас узла (например, /help или /privacy) без base path.
   */
  private function nodeAlias(NodeInterface $node): string {
    try {
      $alias = \Drupal::service('path_alias.manager')->getAliasByPath('/node/' . $node->id());
      if (is_string($alias) && $alias !== '') {
        return '/' . trim($alias, '/');
      }
    }
    catch (\Throwable) {
      // Алиас не критичен: вернём пустую строку.
    }
    return '';
  }

  /**
   * Заголовок страницы из переменных темы или маршрута.
   */
  private function resolvePageTitle(array $variables): string {
    $candidates = [];
    if (isset($variables['page']['#title'])) {
      $candidates[] = $variables['page']['#title'];
    }
    if (isset($variables['title'])) {
      $candidates[] = $variables['title'];
    }
    foreach ($candidates as $candidate) {
      if (is_string($candidate) || (is_object($candidate) && method_exists($candidate, '__toString'))) {
        $text = trim(strip_tags((string) $candidate));
        if ($text !== '') {
          return $text;
        }
      }
    }
    try {
      $route = \Drupal::routeMatch()->getRouteObject();
      if ($route) {
        $title = \Drupal::service('title_resolver')->getTitle(\Drupal::request(), $route);
        if (is_string($title) || (is_object($title) && method_exists($title, '__toString'))) {
          $text = trim(strip_tags((string) $title));
          if ($text !== '') {
            return $text;
          }
        }
      }
    }
    catch (\Throwable) {
      // Заголовок не разрешился: вернём пустую строку.
    }
    return '';
  }

  /**
   * Чистит часть <title> от пустых разделителей по краям.
   *
   * Metatag при пустом токене может отдать « | Астровитянка» или «Название |»;
   * такие края убираем, чтобы в <title> не оставалось висящих «|».
   */
  private function cleanTitlePart(string $title): string {
    $title = trim($title);
    $cleaned = preg_replace('/^[\s\x{00A0}|–—-]+|[\s\x{00A0}|–—-]+$/u', '', $title);
    return is_string($cleaned) ? trim($cleaned) : $title;
  }

  /**
   * Название сайта для <title>.
   */
  private function siteName(): string {
    try {
      $name = trim((string) \Drupal::config('system.site')->get('name'));
      if ($name !== '') {
        return $name;
      }
    }
    catch (\Throwable) {
      // Настройки недоступны: используем название проекта.
    }
    return 'Астровитянка';
  }

  /**
   * Implements hook_preprocess_user().
   */
  #[Hook('preprocess_user')]
  public function preprocessUser(array &$variables): void {
    $user = $variables['user'] ?? NULL;
    if (!$user instanceof UserInterface) {
      return;
    }

    $variables += $this->buildPassport($user);

    // Паспорт зависит от самого пользователя, его контента, рейтинга и шкалы
    // званий: перечисляем теги, чтобы страница не залипала в кэше.
    $variables['#cache']['tags'] = Cache::mergeTags($variables['#cache']['tags'] ?? [], [
      'user:' . (int) $user->id(),
      'user_list',
      'node_list:forum_topic',
      'node_list:contest_entry',
      'comment_list',
      'config:astro_points.settings',
    ]);
    // Счётчик дней на станции растёт сам по себе: ограничиваем время жизни
    // кэша часом, чтобы «На станции» не отставало больше чем на час.
    $variables['#cache']['max-age'] = 3600;
  }

  /**
   * Собирает переменные космического паспорта для user.html.twig.
   *
   * @param \Drupal\user\UserInterface $user
   *   Пользователь, чей профиль открыт.
   *
   * @return array
   *   Переменные passport_*.
   */
  private function buildPassport(UserInterface $user): array {
    $uid = (int) $user->id();
    $points = $user->hasField('field_points') ? (int) $user->get('field_points')->value : 0;
    $levelNumber = $user->hasField('field_level') ? (int) $user->get('field_level')->value : 0;

    /** @var object|null $manager */
    $manager = \Drupal::hasService('astro_points.manager') ? \Drupal::service('astro_points.manager') : NULL;
    $levels = $manager ? (array) $manager->getLevels() : [];
    $totalLevels = count($levels);

    $levelName = '';
    $currentThreshold = 0;
    $nextName = '';
    $nextThreshold = 0;
    $percent = 0;
    $remaining = 0;

    if ($totalLevels > 0) {
      // field_level - кэш номера уровня. Если он разошёлся с баллами или вне
      // шкалы, считаем уровень по порогам: иначе прогресс уехал бы в минус
      // или за 100 %. При недоступном сервисе остаёмся на field_level.
      $calculated = $manager ? (int) $manager->calculateLevel($points) : NULL;
      if ($calculated !== NULL && $calculated >= 1 && $calculated <= $totalLevels) {
        $levelNumber = $calculated;
      }
      if ($levelNumber < 1 || $levelNumber > $totalLevels) {
        $levelNumber = max(1, min($totalLevels, $levelNumber ?: 1));
      }

      $levelInfo = $manager ? (array) $manager->getLevelInfo($levelNumber) : [
        'threshold' => (int) ($levels[$levelNumber - 1]['threshold'] ?? 0),
        'name' => (string) ($levels[$levelNumber - 1]['name'] ?? ''),
      ];
      $levelName = $manager
        ? (string) $manager->getLevelName($levelNumber)
        : (string) ($levelInfo['name'] ?? '');
      $currentThreshold = (int) ($levelInfo['threshold'] ?? 0);

      if ($levelNumber < $totalLevels) {
        $nextInfo = $manager ? (array) $manager->getLevelInfo($levelNumber + 1) : [
          'threshold' => (int) ($levels[$levelNumber]['threshold'] ?? 0),
          'name' => (string) ($levels[$levelNumber]['name'] ?? ''),
        ];
        $nextName = (string) ($nextInfo['name'] ?? '');
        $nextThreshold = (int) ($nextInfo['threshold'] ?? 0);
      }

      if ($nextName !== '' && $nextThreshold > $currentThreshold) {
        // Процент внутри текущей ступени: (баллы - порог) / (след. порог - порог).
        $done = $points - $currentThreshold;
        $span = $nextThreshold - $currentThreshold;
        $percent = (int) round($done / $span * 100);
        $percent = max(0, min(100, $percent));
        $remaining = max(0, $nextThreshold - $points);
      }
      else {
        // Последнее звание: прогресс завершён, следующего порога нет.
        $nextName = '';
        $nextThreshold = $currentThreshold;
        $percent = 100;
        $remaining = 0;
      }
    }
    else {
      // Шкала званий не настроена: паспорт всё равно рендерится.
      $levelNumber = 0;
    }

    $name = trim((string) $user->getDisplayName());
    if ($name === '') {
      $name = 'Участник';
    }
    $slogan = $levelName !== '' ? (self::LEVEL_SLOGANS[$levelName] ?? '') : '';

    $created = (int) $user->getCreatedTime();
    $now = (int) \Drupal::time()->getRequestTime();
    $days = $created > 0 ? max(0, (int) floor(($now - $created) / 86400)) : 0;
    $since = '';
    if ($created > 0) {
      try {
        $since = (string) \Drupal::service('date.formatter')->format($created, 'custom', 'Y');
      }
      catch (\Throwable) {
        $since = '';
      }
    }

    $stats = $this->buildPassportStats($uid);
    $stats['days'] = $days;
    $stats['days_unit'] = $this->pluralize($days, 'день', 'дня', 'дней');

    [$rank, $totalUsers] = $this->resolveRank($user, $points);

    $publicUrl = '/user/' . $uid;
    try {
      $publicUrl = $this->readableUrl((string) Url::fromRoute('entity.user.canonical', ['user' => $uid], ['absolute' => TRUE])->toString());
    }
    catch (\Throwable) {
      // Оставляем относительный путь: ссылка всё равно рабочая.
    }
    $publicLabel = preg_replace('#^https?://#i', '', $publicUrl) ?? $publicUrl;

    $ratingUrl = '/rating';
    try {
      $ratingUrl = (string) Url::fromUri('internal:/rating')->toString();
    }
    catch (\Throwable) {
      // Фолбэк уже задан.
    }

    return [
      'passport_name' => $name,
      'passport_initials' => $this->initials($name),
      'passport_picture' => $this->resolvePicture($user),
      'passport_points' => $points,
      'passport_points_word' => $this->pluralize($points, 'балл', 'балла', 'баллов'),
      'passport_level' => $levelNumber,
      'passport_level_name' => $levelName,
      'passport_level_total' => $totalLevels,
      'passport_slogan' => $slogan,
      'passport_progress_percent' => $percent,
      'passport_remaining' => $remaining,
      'passport_remaining_word' => $this->pluralize($remaining, 'балл', 'балла', 'баллов'),
      'passport_next_name' => $nextName,
      'passport_next_threshold' => $nextThreshold,
      'passport_current_threshold' => $currentThreshold,
      'passport_id' => sprintf('#%06d', $uid),
      'passport_rank' => $rank,
      'passport_total' => $totalUsers,
      'passport_public_url' => $publicUrl,
      'passport_public_label' => $publicLabel,
      'passport_since' => $since,
      'passport_stats' => $stats,
      'passport_levels' => $this->buildLevelBadges($levels, $levelNumber),
      'passport_rating_url' => $ratingUrl,
    ];
  }

  /**
   * Статистика активности: темы форума, комментарии, работы на конкурсах.
   *
   * Считаются только опубликованные сущности. Работа конкурса считается
   * опубликованной, если узел опубликован и статус модерации published
   * (или поле статуса не заполнено). Автор работы - field_user_author,
   * при пустом поле - автор узла uid. Дни на станции добавляет buildPassport().
   *
   * @param int $uid
   *   ID пользователя.
   *
   * @return array{topics: int, comments: int, works: int}
   *   Счётчики активности.
   */
  private function buildPassportStats(int $uid): array {
    $stats = ['topics' => 0, 'comments' => 0, 'works' => 0];

    try {
      $stats['topics'] = (int) $this->entityQuery('node')
        ->condition('type', 'forum_topic')
        ->condition('status', 1)
        ->condition('uid', $uid)
        ->count()
        ->execute();

      $stats['comments'] = (int) $this->entityQuery('comment')
        ->condition('status', 1)
        ->condition('uid', $uid)
        ->count()
        ->execute();

      $works = $this->entityQuery('node')
        ->condition('type', 'contest_entry')
        ->condition('status', 1);
      // Опубликованная работа: статус модерации published. Если поле статуса
      // не заполнено, считаем по статусу узла (status = 1).
      $works->condition($works->orConditionGroup()
        ->condition('field_entry_status', 'published')
        ->condition($works->andConditionGroup()->notExists('field_entry_status')));
      // Автор работы - field_user_author. Если поле не заполнили, считаем
      // автором автора узла (uid): так работа не потеряется в статистике.
      $works->condition($works->orConditionGroup()
        ->condition('field_user_author', $uid)
        ->condition($works->andConditionGroup()
          ->condition('uid', $uid)
          ->notExists('field_user_author')));
      $stats['works'] = (int) $works->count()->execute();
    }
    catch (\Throwable $e) {
      \Drupal::logger('astro')->warning('Паспорт: не удалось посчитать статистику: @message', ['@message' => $e->getMessage()]);
    }

    return $stats;
  }

  /**
   * Место в рейтинге и общее число активных участников.
   *
   * Место - число активных пользователей с большими баллами плюс один.
   * Если запрос не удался, место возвращается как NULL (в шаблоне - прочерк).
   *
   * @param \Drupal\user\UserInterface $user
   *   Пользователь.
   * @param int $points
   *   Сумма баллов пользователя.
   *
   * @return array{0: int|null, 1: int}
   *   Место в рейтинге (или NULL) и всего активных участников.
   */
  private function resolveRank(UserInterface $user, int $points): array {
    $rank = NULL;
    $total = 0;

    try {
      $total = (int) $this->entityQuery('user')
        ->condition('status', 1)
        ->count()
        ->execute();

      if ($user->hasField('field_points')) {
        $greater = (int) $this->entityQuery('user')
          ->condition('status', 1)
          ->condition('field_points', $points, '>')
          ->count()
          ->execute();
        $rank = $greater + 1;
      }
    }
    catch (\Throwable $e) {
      \Drupal::logger('astro')->warning('Паспорт: не удалось посчитать место в рейтинге: @message', ['@message' => $e->getMessage()]);
      return [NULL, 0];
    }

    return [$rank, $total];
  }

  /**
   * Маршрут званий для панели значков.
   *
   * @param array $levels
   *   Шкала из getLevels(): список {threshold, name}.
   * @param int $currentLevel
   *   Номер текущего уровня (0 - шкала не настроена).
   *
   * @return array<int, array<string, mixed>>
   *   Строки маршрута: номер, название, порог, состояние и классы.
   */
  private function buildLevelBadges(array $levels, int $currentLevel): array {
    $badges = [];

    foreach (array_values($levels) as $index => $level) {
      $number = $index + 1;
      $threshold = (int) ($level['threshold'] ?? 0);

      if ($currentLevel > 0 && $number < $currentLevel) {
        $state = 'passed';
      }
      elseif ($currentLevel > 0 && $number === $currentLevel) {
        $state = 'current';
      }
      else {
        $state = 'locked';
      }

      $stateInfo = self::LEVEL_STATES[$state];

      $badges[] = [
        'number' => $number,
        'name' => (string) ($level['name'] ?? ''),
        'threshold' => $threshold,
        'threshold_formatted' => number_format($threshold, 0, ',', ' '),
        'threshold_word' => $this->pluralize($threshold, 'балл', 'балла', 'баллов'),
        'state' => $state,
        'state_label' => $stateInfo['label'],
        'badge_modifier' => $stateInfo['badge'],
        'modifier' => 'ast-level-badge--' . $state,
        'is_current' => $state === 'current',
      ];
    }

    return $badges;
  }

  /**
   * Инициалы для аватара: первые буквы первого и последнего слова.
   *
   * «Капитан Нова» -> «КН», «Никки_2252» -> «Н».
   */
  private function initials(string $name): string {
    $name = trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
    if ($name === '') {
      return 'А';
    }

    $words = explode(' ', $name);
    $first = mb_substr($words[0], 0, 1);
    $last = count($words) > 1 ? mb_substr((string) end($words), 0, 1) : '';
    $initials = mb_strtoupper($first . $last);

    return $initials !== '' ? $initials : 'А';
  }

  /**
   * Русская форма слова для числа: 1 балл, 2 балла, 5 баллов.
   */
  private function pluralize(int $number, string $one, string $few, string $many): string {
    $mod10 = abs($number) % 10;
    $mod100 = abs($number) % 100;

    if ($mod10 === 1 && $mod100 !== 11) {
      return $one;
    }
    if ($mod10 >= 2 && $mod10 <= 4 && ($mod100 < 12 || $mod100 > 14)) {
      return $few;
    }

    return $many;
  }

  /**
   * URL аватара из поля user_picture, если поле есть и заполнено.
   *
   * Сейчас поле user_picture на сайте не настроено: шаблон покажет инициалы.
   */
  private function resolvePicture(UserInterface $user): ?string {
    if (!$user->hasField('user_picture') || $user->get('user_picture')->isEmpty()) {
      return NULL;
    }

    $file = $user->get('user_picture')->entity;
    if ($file === NULL || !method_exists($file, 'getFileUri')) {
      return NULL;
    }

    try {
      return (string) \Drupal::service('file_url_generator')->generateString($file->getFileUri());
    }
    catch (\Throwable) {
      return NULL;
    }
  }

  /**
   * Подписи и кнопки форм входа и восстановления пароля.
   *
   * Разметку и оформление страниц входа даёт page.html.twig (ветка is_auth_page)
   * и css/auth.css; здесь только русские подписи, подсказка и классы кнопок,
   * чтобы форма выглядела как .ast-btn, а не как системная кнопка Drupal.
   * Публичные ссылки, заголовки и хлебные крошки не затрагиваются.
   */
  #[Hook('form_alter')]
  public function formAlter(array &$form, FormStateInterface $form_state, string $form_id): void {
    if ($form_id === 'user_login_form') {
      if (isset($form['name'])) {
        $form['name']['#title'] = 'Логин или email';
      }
      if (isset($form['pass'])) {
        $form['pass']['#title'] = 'Пароль';
      }
      if (isset($form['actions']['submit'])) {
        $form['actions']['submit']['#value'] = 'Войти';
        $form['actions']['submit']['#attributes']['class'][] = 'ast-btn ast-btn--primary ast-btn--lg ast-auth__submit';
      }
    }
    elseif ($form_id === 'user_pass') {
      if (isset($form['name'])) {
        $form['name']['#title'] = 'Логин или email';
      }
      if (isset($form['mail'])) {
        $form['mail']['#markup'] = 'Укажите логин или email, с которым регистрировались.';
      }
      if (isset($form['actions']['submit'])) {
        $form['actions']['submit']['#value'] = 'Восстановить пароль';
        $form['actions']['submit']['#attributes']['class'][] = 'ast-btn ast-btn--primary ast-btn--lg ast-auth__submit';
      }
    }
  }

  /**
   * Базовый entityQuery без проверки доступа (счётчики публичных данных).
   */
  private function entityQuery(string $entityType): QueryInterface {
    return \Drupal::entityTypeManager()->getStorage($entityType)->getQuery()->accessCheck(FALSE);
  }

}
