<?php

declare(strict_types=1);

namespace Drupal\astro_forum\Form;

use Drupal\astro_forum\Service\ForumManager;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Перенос темы в другой форум (/forum/topic/{node}/move).
 */
final class TopicMoveForm extends FormBase {

  /**
   * Конструктор.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ForumManager $manager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('astro_forum.manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'astro_forum_topic_move_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?NodeInterface $node = NULL): array {
    if (!$node instanceof NodeInterface) {
      $node = $this->routeMatch()->getParameter('node');
    }
    if (!$node instanceof NodeInterface || $node->bundle() !== ForumManager::BUNDLE) {
      throw new NotFoundHttpException();
    }

    $currentTid = 0;
    if ($node->hasField(ForumManager::FIELD_FORUM) && !$node->get(ForumManager::FIELD_FORUM)->isEmpty()) {
      $currentTid = (int) $node->get(ForumManager::FIELD_FORUM)->target_id;
    }
    $options = $this->manager->getForumOptions();
    unset($options[$currentTid]);

    $form['#attributes']['class'][] = 'ast-forum-form';
    $form['#attributes']['class'][] = 'ast-card';
    $form['#cache']['max-age'] = 0;

    $form['topic'] = [
      '#type' => 'hidden',
      '#value' => (int) $node->id(),
    ];

    $form['forum'] = [
      '#type' => 'select',
      '#title' => $this->t('Куда перенести'),
      '#options' => $options,
      '#empty_option' => $this->t('Выберите форум'),
      '#required' => TRUE,
      '#required_error' => $this->t('Выберите форум, куда перенести тему.'),
      '#description' => $this->t('Тема переедет вместе с ответами; в журнале появится запись «Перенос в форум X».'),
      '#attributes' => ['class' => ['ast-select']],
      '#wrapper_attributes' => ['class' => ['ast-field']],
    ];

    $form['actions'] = [
      '#type' => 'actions',
      '#attributes' => ['class' => ['ast-forum-form__actions']],
    ];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Перенести'),
      '#button_type' => 'primary',
      '#attributes' => ['class' => ['ast-btn', 'ast-btn--primary']],
    ];
    $form['actions']['cancel'] = [
      '#type' => 'link',
      '#title' => $this->t('Отмена'),
      '#url' => Url::fromRoute('entity.node.canonical', ['node' => $node->id()]),
      '#attributes' => ['class' => ['ast-btn', 'ast-btn--ghost']],
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $tid = (int) $form_state->getValue('forum');
    $nid = (int) $form_state->getValue('topic');
    $node = $this->entityTypeManager->getStorage('node')->load($nid);
    if (!$node instanceof NodeInterface) {
      $form_state->setErrorByName('forum', $this->t('Тема не найдена. Обновите страницу и попробуйте снова.'));
      return;
    }
    $currentTid = 0;
    if ($node->hasField(ForumManager::FIELD_FORUM) && !$node->get(ForumManager::FIELD_FORUM)->isEmpty()) {
      $currentTid = (int) $node->get(ForumManager::FIELD_FORUM)->target_id;
    }
    if ($tid <= 0 || !$this->manager->loadForum($tid)) {
      $form_state->setErrorByName('forum', $this->t('Выберите форум из списка.'));
      return;
    }
    if ($tid === $currentTid) {
      $form_state->setErrorByName('forum', $this->t('Тема уже находится в этом форуме. Выберите другой.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $tid = (int) $form_state->getValue('forum');
    $nid = (int) $form_state->getValue('topic');
    $node = $this->entityTypeManager->getStorage('node')->load($nid);
    $term = $this->manager->loadForum($tid);
    if (!$node instanceof NodeInterface || !$term) {
      $this->messenger()->addError($this->t('Не удалось перенести тему. Обновите страницу и попробуйте снова.'));
      $form_state->setRedirect('astro_forum.index');
      return;
    }

    $node->set(ForumManager::FIELD_FORUM, ['target_id' => (int) $term->id()]);
    $node->save();
    $this->manager->logAction('forum_topic_moved', (int) $node->id(), 'Перенос в форум ' . $term->label());
    $this->messenger()->addStatus($this->t('Тема перенесена в форум «@forum».', ['@forum' => $term->label()]));
    $form_state->setRedirectUrl(Url::fromRoute('entity.node.canonical', ['node' => $node->id()]));
  }

  /**
   * Текущий route match.
   */
  private function routeMatch(): \Drupal\Core\Routing\RouteMatchInterface {
    return \Drupal::routeMatch();
  }

}
