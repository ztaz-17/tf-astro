<?php

declare(strict_types=1);

namespace Drupal\astro_moderation\Form;

use Drupal\astro_moderation\Entity\ContestReportInterface;
use Drupal\astro_moderation\ModerationManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\node\NodeInterface;

/**
 * Форма «Дисквалифицировать работу?»: field_entry_status = disqualified.
 */
final class DisqualifyContestEntryForm extends ContestActionFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'astro_moderation_disqualify_contest_entry_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $report = $this->getReport();
    $this->prepareForm($form);
    $form['summary'] = ['#markup' => $this->reportSummary($report)];

    $entry = $report->getEntry();
    if (!$entry instanceof NodeInterface || $entry->bundle() !== 'contest_entry') {
      $form['warning'] = $this->notice($this->t('Работа не найдена: возможно, она уже удалена. Дисквалифицировать нечего.'));
      $form['actions'] = ['#type' => 'actions', 'cancel' => $this->cancelAction()];
      return $form;
    }
    if ($report->getStatus() !== ContestReportInterface::STATUS_NEW) {
      $form['warning'] = $this->notice($this->t('Эта жалоба уже закрыта. Обновите список.'));
      $form['actions'] = ['#type' => 'actions', 'cancel' => $this->cancelAction()];
      return $form;
    }

    $data = $this->moderationManager->getContestEntryData($entry, 0);
    if ($data['status'] === 'disqualified') {
      $form['warning'] = $this->notice($this->t('Работа уже дисквалифицирована.'));
      $form['actions'] = ['#type' => 'actions', 'cancel' => $this->cancelAction()];
      return $form;
    }

    $form['notice'] = $this->notice($this->t('Работа получит статус «Дисквалифицирована», голоса за неё будут исключены из итогов. Автор получит уведомление с причиной, а решение попадёт в журнал модерации. Жалоба и остальные новые жалобы на эту работу закроются.'));

    $form['reason'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Причина дисквалификации'),
      '#description' => $this->t('Причина обязательна: автор увидит её в уведомлении и в личном кабинете, а запись останется в журнале.'),
      '#attributes' => [
        'placeholder' => $this->t('Например: работа не соответствует требованиям конкурса.'),
        'required' => 'required',
        'aria-required' => 'true',
      ],
      '#rows' => 3,
      '#maxlength' => ModerationManagerInterface::MAX_TEXT_LENGTH,
    ];

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Дисквалифицировать'),
      '#button_type' => 'primary',
    ];
    $form['actions']['cancel'] = $this->cancelAction();

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $reason = trim((string) $form_state->getValue('reason'));
    if ($reason === '') {
      $form_state->setErrorByName('reason', $this->t('Укажите причину: без неё автор не поймёт, что произошло.'));
      return;
    }
    if (mb_strlen($reason) > ModerationManagerInterface::MAX_TEXT_LENGTH) {
      $form_state->setErrorByName('reason', $this->t('Причина дисквалификации не должна превышать @max символов.', [
        '@max' => ModerationManagerInterface::MAX_TEXT_LENGTH,
      ]));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $report = $this->getReport();
    $reason = trim((string) $form_state->getValue('reason'));

    try {
      $this->moderationManager->disqualifyContestEntry($report, $reason);
    }
    catch (\InvalidArgumentException | \RuntimeException) {
      $form_state->setErrorByName('', $this->t('Не удалось выполнить действие. Попробуйте ещё раз.'));
      return;
    }

    $this->messenger()->addStatus($this->t('Работа дисквалифицирована. Автору отправлено уведомление.'));
    $form_state->setRedirect('astro_moderation.contest_reports', [], ['query' => ['status' => 'all']]);
  }

}
