<?php

declare(strict_types=1);

namespace Drupal\astro_notify\Controller;

use Drupal\astro_notify\NotificationInterface;
use Drupal\astro_notify\NotificationManagerInterface;
use Drupal\Component\Utility\Html;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Центр уведомлений пользователя: список и отметки о прочтении.
 *
 * Маршруты:
 * - GET  /user/{user}/notifications — список уведомлений;
 * - POST /user/{user}/notifications/read/{notification} — отметить одно;
 * - POST /user/{user}/notifications/read-all — отметить все.
 *
 * Доступ только владельцу списка или пользователю с правом
 * administer astro_notify. POST-маршруты защищены CSRF-токеном.
 */
final class NotificationController extends ControllerBase {

  /**
   * Сколько уведомлений показывать на одной странице.
   */
  private const PAGE_SIZE = 50;

  /**
   * Конструктор контроллера.
   */
  public function __construct(
    private readonly NotificationManagerInterface $notificationManager,
    private readonly EntityTypeManagerInterface $notificationEntityTypeManager,
    private readonly DateFormatterInterface $dateFormatter,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('astro_notify.manager'),
      $container->get('entity_type.manager'),
      $container->get('date.formatter'),
    );
  }

  /**
   * Проверяет доступ к центру уведомлений пользователя.
   *
   * Владелец видит только свой список, администратор уведомлений — любой.
   */
  public function access(UserInterface $user): AccessResultInterface {
    $account = $this->currentUser();

    if ($account->isAuthenticated() && (int) $account->id() === (int) $user->id()) {
      return AccessResult::allowed()
        ->cachePerUser()
        ->addCacheableDependency($user);
    }

    if ($account->hasPermission('administer astro_notify')) {
      return AccessResult::allowed()->cachePerPermissions();
    }

    return AccessResult::forbidden()
      ->cachePerUser()
      ->addCacheableDependency($user);
  }

  /**
   * Показывает уведомления пользователя.
   *
   * Сортировка: непрочитанные сначала, затем свежие сверху.
   */
  public function listing(UserInterface $user): array {
    $uid = (int) $user->id();
    $storage = $this->notificationEntityTypeManager->getStorage('notification');

    $query = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('uid', $uid)
      ->sort('status', 'DESC')
      ->sort('created', 'DESC')
      ->sort('id', 'DESC');
    $query->pager(self::PAGE_SIZE);
    $ids = $query->execute();
    $notifications = $ids !== [] ? $storage->loadMultiple($ids) : [];
    $unread = $this->notificationManager->getUnreadCount($uid);

    $build = [
      '#cache' => [
        // Ссылки действий содержат CSRF-токен текущей сессии, а список
        // зависит от владельца.
        'contexts' => ['user', 'session'],
        'max-age' => 0,
      ],
    ];

    $build['summary'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('Непрочитанных: @count', ['@count' => $unread]),
      '#attributes' => ['class' => ['astro-notify__summary']],
    ];

    if ($unread > 0) {
      $build['read_all'] = $this->buildActionForm(
        'astro_notify.notifications.read_all',
        ['user' => $uid],
        $this->t('Отметить все прочитанными'),
        'astro-notify__read-all',
      );
    }

    if ($notifications === []) {
      $build['empty'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('Уведомлений пока нет.'),
        '#attributes' => ['class' => ['astro-notify__empty']],
      ];

      return $build;
    }

    $rows = [];
    foreach ($notifications as $notification) {
      if ($notification instanceof NotificationInterface) {
        $rows[] = $this->buildRow($notification, $uid);
      }
    }

    $build['table'] = [
      '#type' => 'table',
      '#header' => [
        $this->t('Уведомление'),
        $this->t('Категория'),
        $this->t('Ссылка'),
        $this->t('Дата'),
        $this->t('Статус'),
        $this->t('Действие'),
      ],
      '#rows' => $rows,
      '#attributes' => ['class' => ['astro-notify__table']],
    ];
    $build['pager'] = ['#type' => 'pager'];

    return $build;
  }

  /**
   * Отмечает одно уведомление прочитанным.
   */
  public function markRead(UserInterface $user, NotificationInterface $notification): RedirectResponse {
    if ((int) $notification->getOwnerId() !== (int) $user->id()) {
      throw new NotFoundHttpException();
    }

    $this->notificationManager->markRead($notification, (int) $user->id());
    $this->messenger()->addStatus($this->t('Уведомление отмечено как прочитанное.'));

    return $this->redirect('astro_notify.notifications', ['user' => $user->id()]);
  }

  /**
   * Отмечает все уведомления пользователя прочитанными.
   */
  public function markAllRead(UserInterface $user): RedirectResponse {
    $this->notificationManager->markAllRead((int) $user->id());
    $this->messenger()->addStatus($this->t('Все уведомления отмечены как прочитанные.'));

    return $this->redirect('astro_notify.notifications', ['user' => $user->id()]);
  }

  /**
   * Собирает строку таблицы уведомлений.
   */
  private function buildRow(NotificationInterface $notification, int $ownerUid): array {
    $unread = $notification->isUnread();

    $titleCell = [
      '#type' => 'container',
      'title' => [
        '#type' => 'html_tag',
        '#tag' => 'span',
        // html_tag фильтрует строки через Xss::filterAdmin, поэтому
        // заголовок экранируем сами и помечаем как безопасный.
        '#value' => Markup::create(Html::escape($notification->getTitleText())),
        '#attributes' => ['class' => ['astro-notify__title']],
      ],
    ];
    $body = $notification->getBodyText();
    if ($body !== '') {
      // Текст выводим как обычный текст: экранируем и сохраняем переносы строк.
      $titleCell['body'] = [
        '#type' => 'html_tag',
        '#tag' => 'div',
        '#value' => Markup::create(nl2br(Html::escape($body))),
        '#attributes' => ['class' => ['astro-notify__body']],
      ];
    }

    $statusCell = [
      '#type' => 'html_tag',
      '#tag' => 'span',
      '#value' => $unread ? $this->t('Непрочитано') : $this->t('Прочитано'),
      '#attributes' => [
        'class' => [
          'astro-notify__status',
          $unread ? 'astro-notify__status--unread' : 'astro-notify__status--read',
        ],
      ],
    ];

    // В таблице ячейка-массив трактуется как набор атрибутов, поэтому
    // рендер-массивы оборачиваем в ключ data.
    return [
      ['data' => $titleCell],
      $notification->getCategoryLabel(),
      ['data' => $this->buildLinkCell($notification->getLinkPath())],
      $this->dateFormatter->format($notification->getCreatedTime(), 'astro_date_datetime'),
      ['data' => $statusCell],
      $unread
        ? [
          'data' => $this->buildActionForm(
            'astro_notify.notifications.read',
            ['user' => $ownerUid, 'notification' => (int) $notification->id()],
            $this->t('Отметить прочитанным'),
            'astro-notify__mark-read',
          ),
        ]
        : '—',
    ];
  }

  /**
   * Собирает ссылку для перехода по уведомлению.
   */
  private function buildLinkCell(string $link): array {
    if ($link === '') {
      return ['#plain_text' => '—'];
    }

    try {
      $url = Url::fromUserInput($link);
    }
    catch (\InvalidArgumentException) {
      return ['#plain_text' => $link];
    }

    return [
      '#type' => 'link',
      '#title' => $link,
      '#url' => $url,
    ];
  }

  /**
   * Собирает POST-форму действия с CSRF-токеном.
   *
   * У маршрутов с требованием _csrf_token токен добавляется в URL при
   * генерации ссылки через Url::fromRoute().
   */
  private function buildActionForm(string $routeName, array $parameters, TranslatableMarkup $label, string $cssClass): array {
    $action = Url::fromRoute($routeName, $parameters)->toString();

    return [
      '#type' => 'inline_template',
      '#template' => '<form method="post" action="{{ action }}" class="{{ css_class }}"><button type="submit" class="button button--small">{{ label }}</button></form>',
      '#context' => [
        'action' => $action,
        'label' => $label,
        'css_class' => $cssClass,
      ],
    ];
  }

}
