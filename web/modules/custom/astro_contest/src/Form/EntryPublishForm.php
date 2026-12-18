<?php

declare(strict_types=1);

namespace Drupal\astro_contest\Form;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\astro_contest\Service\ContestManager;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Кнопка «Опубликовать» в карточке очереди заявок.
 *
 * Форма отправляется на текущую страницу очереди; после успеха - редирект
 * обратно с сохранением фильтра status. Уведомления автору и жюри, запись в
 * журнал и смена статуса - в ContestManager::publishEntry().
 */
final class EntryPublishForm extends DynamicFormBase {

  /**
   * Конструктор формы.
   */
  public function __construct(
    private readonly ContestManager $manager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('astro_contest.manager'));
  }

  /**
   * {@inheritdoc}
   */
  protected function defaultFormId(): string {
    return 'astro_contest_entry_publish_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?NodeInterface $entry = NULL): array {
    if (!$entry instanceof NodeInterface || !$this->manager->isEntry($entry)) {
      return [];
    }
    $form['#action'] = $this->queueUrl();
    $form['#attributes']['class'][] = 'ast-queue-card__inline-form';
    $form['#cache']['max-age'] = 0;

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => 'Опубликовать',
      '#button_type' => 'primary',
      '#attributes' => ['class' => ['ast-btn', 'ast-btn--primary', 'ast-btn--sm']],
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $args = $form_state->getBuildInfo()['args'] ?? [];
    $entry = $args[0] ?? NULL;
    if (!$entry instanceof NodeInterface || !$this->manager->isEntry($entry)) {
      $form_state->setErrorByName('', $this->t('Заявка не найдена. Обновите страницу.'));
      return;
    }
    if ($this->manager->entryStatus($entry) === 'published') {
      $form_state->setErrorByName('', $this->t('Работа уже опубликована.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $args = $form_state->getBuildInfo()['args'] ?? [];
    $entry = $args[0] ?? NULL;
    if (!$entry instanceof NodeInterface || !$this->manager->isEntry($entry)) {
      return;
    }
    $this->manager->publishEntry($entry);
    $this->messenger()->addStatus($this->t('Работа «@title» опубликована. Автор и жюри получили уведомления.', [
      '@title' => (string) $entry->label(),
    ]));

    $response = new RedirectResponse($this->queueUrl(), Response::HTTP_SEE_OTHER);
    $response->headers->set('Cache-Control', 'no-store, private');
    $form_state->setResponse($response);
  }

  /**
   * URL очереди с текущим фильтром status.
   */
  private function queueUrl(): string {
    $status = (string) \Drupal::request()->query->get('status', 'moderation');
    if (!in_array($status, ['moderation', 'published', 'rejected', 'disqualified', 'all'], TRUE)) {
      $status = 'moderation';
    }
    try {
      return Url::fromRoute('astro_contest.entries_queue', [], ['query' => ['status' => $status]])->toString();
    }
    catch (\Throwable) {
      return '/admin/community/contest-entries?status=' . $status;
    }
  }

}
