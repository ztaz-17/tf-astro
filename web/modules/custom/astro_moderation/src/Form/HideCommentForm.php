<?php

declare(strict_types=1);

namespace Drupal\astro_moderation\Form;

use Drupal\astro_moderation\Entity\CommentReportInterface;
use Drupal\astro_moderation\ModerationManagerInterface;
use Drupal\comment\CommentInterface;
use Drupal\Core\Form\FormStateInterface;

/**
 * Форма «Скрыть комментарий?» из очереди жалоб.
 *
 * Комментарий получает статус 0 (unpublished), жалоба и остальные новые
 * жалобы на этот комментарий закрываются как решённые, автору уходит
 * уведомление через astro_notify, действие пишется в журнал модерации.
 */
final class HideCommentForm extends ReportActionFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'astro_moderation_hide_comment_form';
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
      $form['warning'] = $this->notice($this->t('Комментарий не найден: возможно, он уже удалён. Скрывать нечего.'));
      $form['actions'] = ['#type' => 'actions', 'cancel' => $this->cancelAction()];
      return $form;
    }

    if ($report->getStatus() !== CommentReportInterface::STATUS_NEW) {
      $form['warning'] = $this->notice($this->t('Эта жалоба уже закрыта. Обновите список.'));
      $form['actions'] = ['#type' => 'actions', 'cancel' => $this->cancelAction()];
      return $form;
    }

    if (!$comment->isPublished()) {
      $form['warning'] = $this->notice($this->t('Комментарий уже скрыт. Если его нужно вернуть, восстановите его из очереди жалоб.'));
      $form['actions'] = ['#type' => 'actions', 'cancel' => $this->cancelAction()];
      return $form;
    }

    $form['notice'] = $this->notice($this->t('Комментарий исчезнет из обсуждения. Автор получит уведомление с причиной, а решение попадёт в журнал модерации. Жалоба и остальные новые жалобы на этот комментарий закроются.'));

    $form['reason'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Причина скрытия'),
      '#description' => $this->t('Причина обязательна: автор увидит её в уведомлении, а запись останется в журнале.'),
      '#attributes' => [
        'placeholder' => $this->t('Например: оскорбления в адрес участника обсуждения.'),
        'required' => 'required',
        'aria-required' => 'true',
      ],
      '#rows' => 3,
      '#maxlength' => ModerationManagerInterface::MAX_TEXT_LENGTH,
    ];

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Скрыть комментарий'),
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
      $form_state->setErrorByName('reason', $this->t('Причина скрытия не должна превышать @max символов.', [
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
      $this->moderationManager->hideComment($report, $reason);
    }
    catch (\InvalidArgumentException | \RuntimeException $e) {
      $form_state->setErrorByName('', $this->t('Не удалось выполнить действие. Попробуйте ещё раз.'));
      return;
    }

    $this->messenger()->addStatus($this->t('Комментарий скрыт. Автору отправлено уведомление.'));
    $form_state->setRedirect('astro_moderation.reports', [], ['query' => ['status' => 'all']]);
  }

}
