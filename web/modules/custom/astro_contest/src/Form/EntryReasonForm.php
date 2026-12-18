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
 * Форма причины для действий «Отклонить» и «Дисквалифицировать» в очереди.
 *
 * Причина обязательна: она сохраняется в field_reject_reason, попадает в
 * уведомление автору и в журнал модерации.
 */
final class EntryReasonForm extends DynamicFormBase {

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
    return 'astro_contest_entry_reason_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?NodeInterface $entry = NULL, string $action = 'reject'): array {
    if (!$entry instanceof NodeInterface || !$this->manager->isEntry($entry)) {
      return [];
    }
    $isDisqualify = $action === 'disqualify';

    $form['#action'] = $this->queueUrl();
    $form['#attributes']['class'][] = 'ast-queue-card__inline-form';
    $form['#attributes']['data-astro-reason-form'] = $action;
    $form['#cache']['max-age'] = 0;

    $form['reason'] = [
      '#type' => 'textarea',
      '#title' => $isDisqualify ? 'Причина дисквалификации' : 'Причина отклонения',
      '#required' => TRUE,
      '#required_error' => $isDisqualify ? 'Укажите причину дисквалификации.' : 'Укажите причину отклонения.',
      '#rows' => 2,
      '#maxlength' => 1000,
      '#attributes' => [
        'class' => ['ast-textarea', 'ast-queue-card__reason'],
        'maxlength' => 1000,
        'placeholder' => $isDisqualify ? 'Например: работа нарушает правила конкурса' : 'Например: не хватает описания или файла',
      ],
      '#wrapper_attributes' => ['class' => ['ast-field']],
    ];

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $isDisqualify ? 'Дисквалифицировать' : 'Отклонить заявку',
      '#button_type' => $isDisqualify ? 'danger' : 'secondary',
      '#attributes' => ['class' => $isDisqualify ? ['ast-btn', 'ast-btn--danger', 'ast-btn--sm'] : ['ast-btn', 'ast-btn--secondary', 'ast-btn--sm']],
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $args = $form_state->getBuildInfo()['args'] ?? [];
    $entry = $args[0] ?? NULL;
    $action = (string) ($args[1] ?? 'reject');
    if (!$entry instanceof NodeInterface || !$this->manager->isEntry($entry)) {
      $form_state->setErrorByName('', $this->t('Заявка не найдена. Обновите страницу.'));
      return;
    }
    $reason = trim((string) $form_state->getValue('reason'));
    if ($reason === '') {
      $form_state->setErrorByName('reason', $this->t('Укажите причину: без неё действие не выполняется.'));
      return;
    }
    if (mb_strlen($reason, 'UTF-8') > 1000) {
      $form_state->setErrorByName('reason', $this->t('Причина слишком длинная: не больше 1000 знаков.'));
      return;
    }
    $status = $this->manager->entryStatus($entry);
    if ($action === 'disqualify' && $status === 'disqualified') {
      $form_state->setErrorByName('', $this->t('Работа уже дисквалифицирована.'));
    }
    elseif ($action === 'reject' && $status === 'rejected') {
      $form_state->setErrorByName('', $this->t('Работа уже отклонена.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $args = $form_state->getBuildInfo()['args'] ?? [];
    $entry = $args[0] ?? NULL;
    $action = (string) ($args[1] ?? 'reject');
    if (!$entry instanceof NodeInterface || !$this->manager->isEntry($entry)) {
      return;
    }
    $reason = trim((string) $form_state->getValue('reason'));
    try {
      $this->manager->rejectEntry($entry, $action, $reason);
    }
    catch (\Throwable $e) {
      $this->messenger()->addError($e->getMessage());
      $response = new RedirectResponse($this->queueUrl(), Response::HTTP_SEE_OTHER);
      $form_state->setResponse($response);
      return;
    }

    $this->messenger()->addStatus($action === 'disqualify'
      ? $this->t('Работа «@title» дисквалифицирована. Автор получил уведомление с причиной.', ['@title' => (string) $entry->label()])
      : $this->t('Заявка «@title» отклонена. Автор получил уведомление с причиной.', ['@title' => (string) $entry->label()]));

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
