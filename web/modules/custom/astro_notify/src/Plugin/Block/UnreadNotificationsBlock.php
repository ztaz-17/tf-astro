<?php

declare(strict_types=1);

namespace Drupal\astro_notify\Plugin\Block;

use Drupal\astro_notify\NotificationManagerInterface;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Блок со счётчиком непрочитанных уведомлений текущего пользователя.
 *
 * Виден только авторизованным. В шапку не встраивается: блок можно
 * разместить в любой области через админку или конфигурацию блоков.
 */
#[Block(
  id: 'astro_notify_unread',
  admin_label: new TranslatableMarkup('Счётчик непрочитанных уведомлений'),
  category: new TranslatableMarkup('Астровитянка'),
)]
final class UnreadNotificationsBlock extends BlockBase implements ContainerFactoryPluginInterface {

  /**
   * Конструктор блока.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    private readonly AccountInterface $currentUser,
    private readonly NotificationManagerInterface $notificationManager,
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
      $container->get('current_user'),
      $container->get('astro_notify.manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function blockAccess(AccountInterface $account): AccessResultInterface {
    return AccessResult::allowedIf($account->isAuthenticated())->cachePerUser();
  }

  /**
   * {@inheritdoc}
   */
  public function build(): array {
    $account = $this->currentUser;
    $count = $this->notificationManager->getUnreadCount((int) $account->id());

    return [
      '#type' => 'link',
      '#title' => $this->t('Уведомления (@count)', ['@count' => $count]),
      '#url' => Url::fromRoute('astro_notify.notifications', ['user' => $account->id()]),
      '#attributes' => [
        'class' => ['astro-notify__counter'],
        'data-unread-count' => (string) $count,
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheContexts(): array {
    return Cache::mergeContexts(parent::getCacheContexts(), ['user']);
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheTags(): array {
    return Cache::mergeTags(parent::getCacheTags(), ['notification_list']);
  }

}
