<?php

declare(strict_types=1);

namespace Drupal\astro_community\Form;

use Drupal\astro_community\Service\CommunityManager;
use Drupal\comment\CommentInterface;
use Drupal\Core\Entity\ContentEntityDeleteForm;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Подтверждение удаления комментария с мягким удалением при ответах/жалобах.
 *
 * Подменяет обработчик формы удаления комментария (entity.comment.delete_form)
 * через hook_entity_type_alter, поэтому и ссылка «Удалить», и прямой заход на
 * /comment/{cid}/delete идут через эту форму.
 */
final class CommentDeleteForm extends ContentEntityDeleteForm {

  /**
   * Менеджер сообщества.
   */
  private CommunityManager $communityManager;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    /** @var static $instance */
    $instance = parent::create($container);
    $instance->communityManager = $container->get('astro_community.manager');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): \Stringable|string {
    return $this->t('Удалить комментарий?');
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): \Stringable|string {
    return $this->t('Комментарий исчезнет из обсуждения. Если на него уже ответили, на месте комментария останется пометка «Комментарий удалён», а ответы сохранятся.');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): \Stringable|string {
    return $this->t('Удалить');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelText(): \Stringable|string {
    return $this->t('Оставить');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    $entity = $this->getEntity();
    if ($entity instanceof CommentInterface) {
      $commented = $entity->getCommentedEntity();
      if ($commented !== NULL) {
        return $commented->toUrl('canonical');
      }
    }

    return Url::fromRoute('<front>');
  }

  /**
   * {@inheritdoc}
   */
  protected function getRedirectUrl(): Url {
    return $this->getCancelUrl();
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $entity = $this->getEntity();
    if (!$entity instanceof CommentInterface) {
      parent::submitForm($form, $form_state);
      return;
    }

    $cid = (int) $entity->id();
    $uid = (int) $this->currentUser()->id();
    $commented = $entity->getCommentedEntity();

    try {
      if ($this->communityManager->shouldSoftDelete($cid)) {
        // Есть ответы или активные жалобы: оставляем заглушку в дереве.
        $this->communityManager->markDeleted($cid, $uid);
        $this->logger('astro_community')->info('Комментарий @cid мягко удалён пользователем @uid.', [
          '@cid' => $cid,
          '@uid' => $uid,
        ]);
        $redirect = $commented !== NULL
          ? $commented->toUrl('canonical', ['fragment' => 'comment-' . $cid])
          : Url::fromRoute('<front>');
      }
      else {
        $entity->delete();
        $this->logger('comment')->info('Удалён комментарий @cid пользователем @uid.', [
          '@cid' => $cid,
          '@uid' => $uid,
        ]);
        $redirect = $this->getCancelUrl();
      }
      $this->messenger()->addStatus($this->t('Комментарий удалён.'));
      $form_state->setRedirectUrl($redirect);
    }
    catch (\Throwable $e) {
      $this->logger('astro_community')->error('Не удалось удалить комментарий @cid: @message', [
        '@cid' => $cid,
        '@message' => $e->getMessage(),
      ]);
      $this->messenger()->addError($this->t('Не удалось удалить комментарий. Попробуйте ещё раз.'));
      $form_state->setRedirectUrl($this->getCancelUrl());
    }
  }

}
