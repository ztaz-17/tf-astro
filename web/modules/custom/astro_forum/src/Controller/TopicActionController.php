<?php

declare(strict_types=1);

namespace Drupal\astro_forum\Controller;

use Drupal\astro_forum\Service\ForumManager;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\TermInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * POST-действия модератора над темой: pin/unpin/close/open/delete/restore.
 *
 * Маршрут защищён правом moderate forum и CSRF-токеном (query token).
 */
final class TopicActionController extends ControllerBase {

  /**
   * Конструктор.
   */
  public function __construct(
    private readonly ForumManager $manager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('astro_forum.manager'),
    );
  }

  /**
   * Выполняет действие и возвращает редирект с сообщением.
   */
  public function handle(NodeInterface $node, string $action): RedirectResponse {
    if ($node->bundle() !== ForumManager::BUNDLE) {
      throw new NotFoundHttpException();
    }
    if (!in_array($action, ['pin', 'unpin', 'close', 'open', 'delete', 'restore'], TRUE)) {
      throw new NotFoundHttpException();
    }

    $nid = (int) $node->id();
    $target = $node->toUrl('canonical')->toString();
    $message = '';
    $status = 'status';

    switch ($action) {
      case 'pin':
        if ($node->hasField(ForumManager::FIELD_PINNED)) {
          $node->set(ForumManager::FIELD_PINNED, 1)->save();
          $this->manager->logAction('forum_topic_pinned', $nid, 'Закрепление темы');
          $message = 'Тема закреплена.';
        }
        break;

      case 'unpin':
        if ($node->hasField(ForumManager::FIELD_PINNED)) {
          $node->set(ForumManager::FIELD_PINNED, 0)->save();
          $this->manager->logAction('forum_topic_unpinned', $nid, 'Открепление темы');
          $message = 'Тема откреплена.';
        }
        break;

      case 'close':
        if ($node->hasField(ForumManager::FIELD_CLOSED)) {
          $node->set(ForumManager::FIELD_CLOSED, 1)->save();
          $this->manager->logAction('forum_topic_closed', $nid, 'Закрытие темы');
          $message = 'Тема закрыта. Новые ответы не принимаются.';
        }
        break;

      case 'open':
        if ($node->hasField(ForumManager::FIELD_CLOSED)) {
          $node->set(ForumManager::FIELD_CLOSED, 0)->save();
          $this->manager->logAction('forum_topic_opened', $nid, 'Открытие темы');
          $message = 'Тема открыта. Ответы снова доступны.';
        }
        break;

      case 'delete':
        $node->setUnpublished()->save();
        $this->manager->logAction('forum_topic_hidden', $nid, 'Скрытие темы');
        $message = 'Тема скрыта. Читатели её больше не видят.';
        $status = 'status';
        $target = $this->forumTarget($node);
        break;

      case 'restore':
        $node->setPublished()->save();
        $this->manager->logAction('forum_topic_restored', $nid, 'Восстановление темы');
        $message = 'Тема восстановлена и снова видна читателям.';
        $status = 'status';
        break;
    }

    if ($message === '') {
      $this->messenger()->addError('Не удалось выполнить действие: поле темы не настроено.');
    }
    else {
      $this->messenger()->addMessage($message, $status);
    }

    return new RedirectResponse($target);
  }

  /**
   * URL форума темы (или главной форума).
   */
  private function forumTarget(NodeInterface $node): string {
    if ($node->hasField(ForumManager::FIELD_FORUM) && !$node->get(ForumManager::FIELD_FORUM)->isEmpty()) {
      $term = $node->get(ForumManager::FIELD_FORUM)->entity;
      if ($term instanceof TermInterface && $this->manager->isForum($term)) {
        return $this->manager->forumUrl((int) $term->id());
      }
    }
    try {
      return Url::fromRoute('astro_forum.index')->toString();
    }
    catch (\Throwable $e) {
      return base_path() . 'forum';
    }
  }

}
