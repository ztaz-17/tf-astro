<?php

declare(strict_types=1);

namespace Drupal\astro_moderation\Form;

use Drupal\astro_moderation\Entity\ContestReportInterface;
use Drupal\astro_moderation\ModerationManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\node\NodeInterface;

/**
 * Форма «Восстановить работу?»: field_entry_status = published.
 */
final class RestoreContestEntryForm extends ContestActionFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'astro_moderation_restore_contest_entry_form';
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
      $form['warning'] = $this->notice($this->t('Работа не найдена: возможно, она уже удалена. Восстанавливать нечего.'));
      $form['actions'] = ['#type' => 'actions', 'cancel' => $this->cancelAction()];
      return $form;
    }

    $data = $this->moderationManager->getContestEntryData($entry, 0);
    if ($data['public']) {
      $form['warning'] = $this->notice($this->t('Работа уже опубликована.'));
      $form['actions'] = ['#type' => 'actions', 'cancel' => $this->cancelAction()];
      return $form;
    }
    if (!in_array($data['status'], ['rejected', 'disqualified'], TRUE)) {
      $form['warning'] = $this->notice($this->t('Восстановить можно только скрытую или дисквалифицированную работу.'));
      $form['actions'] = ['#type' => 'actions', 'cancel' => $this->cancelAction()];
      return $form;
    }

    if ($report->getStatus() === ContestReportInterface::STATUS_REJECTED) {
      $form['notice'] = $this->notice($this->t('Работа снова станет опубликованной. Жалоба уже отклонена, её статус останется «Отклонена»; восстановление попадёт в журнал модерации, автор получит уведомление.'));
    }
    else {
      $form['notice'] = $this->notice($this->t('Работа снова станет опубликованной (статус «Опубликована»). Автор получит уведомление, а решение попадёт в журнал модерации.'));
    }

    $form['reason'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Причина восстановления'),
      '#description' => $this->t('Необязательно. Пригодится в журнале модерации.'),
      '#attributes' => [
        'placeholder' => $this->t('Например: жалоба на работу оказалась необоснованной.'),
      ],
      '#rows' => 3,
      '#maxlength' => ModerationManagerInterface::MAX_TEXT_LENGTH,
    ];

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Восстановить'),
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
    if (mb_strlen($reason) > ModerationManagerInterface::MAX_TEXT_LENGTH) {
      $form_state->setErrorByName('reason', $this->t('Причина восстановления не должна превышать @max символов.', [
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
      $this->moderationManager->restoreContestEntry($report, $reason);
    }
    catch (\InvalidArgumentException | \RuntimeException) {
      $form_state->setErrorByName('', $this->t('Не удалось выполнить действие. Попробуйте ещё раз.'));
      return;
    }

    $this->messenger()->addStatus($this->t('Работа восстановлена. Автору отправлено уведомление.'));
    $form_state->setRedirect('astro_moderation.contest_reports', [], ['query' => ['status' => 'all']]);
  }

}
