<?php

declare(strict_types=1);

namespace Drupal\astro_moderation\Form;

use Drupal\astro_moderation\Entity\CommentReportInterface;
use Drupal\astro_moderation\ModerationManagerInterface;
use Drupal\comment\CommentInterface;
use Drupal\Core\Form\FormStateInterface;

/**
 * Форма «Восстановить комментарий?»: возвращает status 1 скрытому комментарию.
 *
 * Автор комментария получает уведомление через astro_notify, действие
 * пишется в журнал модерации. Отклонённая жалоба комментарий не меняла,
 * поэтому восстановление по ней недоступно.
 */
final class RestoreCommentForm extends ReportActionFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'astro_moderation_restore_comment_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $report = $this->getReport();
    $this->prepareForm($form);

    $form['summary'] = ['#markup' => $this->reportSummary($report)];

    $comment = $report->getComment();
    if (!$comment instanceof CommentInterface) {
      $form['warning'] = $this->notice($this->t('Комментарий не найден: возможно, он уже удалён. Восстанавливать нечего.'));
      $form['actions'] = ['#type' => 'actions', 'cancel' => $this->cancelAction()];
      return $form;
    }

    if ($comment->isPublished()) {
      $form['warning'] = $this->notice($this->t('Комментарий уже опубликован.'));
      $form['actions'] = ['#type' => 'actions', 'cancel' => $this->cancelAction()];
      return $form;
    }

    if ($report->getStatus() === CommentReportInterface::STATUS_REJECTED) {
      $form['notice'] = $this->notice($this->t('Комментарий снова появится в обсуждении. Жалоба уже отклонена, её статус останется «Отклонена»; восстановление попадёт в журнал модерации, автор получит уведомление.'));
    }
    else {
      $form['notice'] = $this->notice($this->t('Комментарий снова появится в обсуждении. Автор получит уведомление, а решение попадёт в журнал модерации.'));
    }

    $form['reason'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Причина восстановления'),
      '#description' => $this->t('Необязательно. Пригодится в журнале модерации.'),
      '#attributes' => [
        'placeholder' => $this->t('Например: жалоба на комментарий оказалась необоснованной.'),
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
      $this->moderationManager->restoreComment($report, $reason);
    }
    catch (\InvalidArgumentException | \RuntimeException) {
      $form_state->setErrorByName('', $this->t('Не удалось выполнить действие. Попробуйте ещё раз.'));
      return;
    }

    $this->messenger()->addStatus($this->t('Комментарий восстановлен. Автору отправлено уведомление.'));
    $form_state->setRedirect('astro_moderation.reports', [], ['query' => ['status' => 'all']]);
  }

}
