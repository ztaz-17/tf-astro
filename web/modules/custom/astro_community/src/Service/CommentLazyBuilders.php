<?php

declare(strict_types=1);

namespace Drupal\astro_community\Service;

use Drupal\comment\CommentInterface;
use Drupal\Core\Entity\EntityFormBuilderInterface;
use Drupal\Core\Form\EnforcedResponseException;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Security\TrustedCallbackInterface;
use Psr\Log\LoggerInterface;

/**
 * Lazy builders для встроенных форм ответа и виджетов сообщества.
 */
final class CommentLazyBuilders implements TrustedCallbackInterface {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly EntityFormBuilderInterface $entityFormBuilder,
    private readonly CommunityManager $manager,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Строит встроенную форму ответа на комментарий.
   */
  public function renderReplyForm(int $cid): array {
    try {
      $parent = $this->entityTypeManager->getStorage('comment')->load($cid);
      if (!$parent instanceof CommentInterface) {
        return [];
      }
      $account = \Drupal::currentUser();
      if (!$this->manager->canReply($parent, $account)) {
        return [];
      }

      $reply = $this->entityTypeManager->getStorage('comment')->create([
        'entity_type' => $parent->getCommentedEntityTypeId(),
        'entity_id' => $parent->getCommentedEntityId(),
        'field_name' => $parent->getFieldName(),
        'comment_type' => $parent->bundle(),
        'pid' => $parent->id(),
      ]);

      $form = $this->entityFormBuilder->getForm($reply);
      if (is_array($form)) {
        $form['#attributes']['class'][] = 'ast-comment-form';
        $form['#attributes']['class'][] = 'ast-comment-form--reply';
        $form['#attributes']['data-astro-reply-form'] = 'true';
      }

      return is_array($form) ? $form : [];
    }
    catch (EnforcedResponseException $e) {
      // Штатный сигнал Form API: отправленная форма требует редирект.
      // Его нельзя глотать, иначе вместо редиректа отрисуется страница.
      throw $e;
    }
    catch (\Throwable $e) {
      $this->logger->error('Не удалось построить форму ответа на комментарий @cid: @class @message', [
        '@cid' => $cid,
        '@class' => get_class($e),
        '@message' => $e->getMessage(),
      ]);
      return [];
    }
  }

  /**
   * {@inheritdoc}
   */
  public static function trustedCallbacks(): array {
    return ['renderReplyForm'];
  }

}
