<?php

declare(strict_types=1);

namespace Drupal\astro_moderation\Form;

use Drupal\astro_moderation\Entity\CommentReportInterface;
use Drupal\astro_moderation\ModerationManagerInterface;
use Drupal\comment\CommentInterface;
use Drupal\Core\Form\FormStateInterface;

/**
 * Форма «Отклонить жалобу?»: комментарий не трогаем, жалоба закрывается.
 *
 * Уведомление автору комментария не отправляется: его сообщение не менялось.
 */
final class RejectReportForm extends ReportActionFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'astro_moderation_reject_report_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $report = $this->getReport();
    $this->prepareForm($form);

    $form['summary'] = ['#markup' => $this->reportSummary($report)];

    if ($report->getStatus() !== CommentReportInterface::STATUS_NEW) {
      $form['warning'] = $this->notice($this->t('Эта жалоба уже закрыта. Обновите список.'));
      $form['actions'] = ['#type' => 'actions', 'cancel' => $this->cancelAction()];
      return $form;
    }

    $comment = $report->getComment();
    if ($comment instanceof CommentInterface && !$comment->isPublished()) {
      $form['notice'] = $this->notice($this->t('Жалоба закроется, комментарий останется как есть. Сейчас комментарий скрыт: отклонение жалобы его не восстановит, для этого используйте «Восстановить комментарий» в решающей жалобе.'));
    }
    else {
      $form['notice'] = $this->notice($this->t('Жалоба закроется, комментарий останется как есть. Решение попадёт в журнал модерации.'));
    }

    $form['resolution_note'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Комментарий к решению'),
      '#description' => $this->t('Необязательно. Видно только модераторам и попадёт в журнал.'),
      '#attributes' => [
        'placeholder' => $this->t('Например: нарушений правил не найдено.'),
      ],
      '#rows' => 3,
      '#maxlength' => ModerationManagerInterface::MAX_TEXT_LENGTH,
    ];

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Отклонить жалобу'),
      '#button_type' => 'primary',
    ];
    $form['actions']['cancel'] = $this->cancelAction();

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $note = trim((string) $form_state->getValue('resolution_note'));
    if (mb_strlen($note) > ModerationManagerInterface::MAX_TEXT_LENGTH) {
      $form_state->setErrorByName('resolution_note', $this->t('Комментарий к решению не должен превышать @max символов.', [
        '@max' => ModerationManagerInterface::MAX_TEXT_LENGTH,
      ]));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $report = $this->getReport();
    $note = trim((string) $form_state->getValue('resolution_note'));

    try {
      $this->moderationManager->rejectReport($report, $note);
    }
    catch (\RuntimeException) {
      $form_state->setErrorByName('', $this->t('Эта жалоба уже закрыта. Обновите список.'));
      return;
    }
    catch (\InvalidArgumentException) {
      $form_state->setErrorByName('', $this->t('Не удалось выполнить действие. Попробуйте ещё раз.'));
      return;
    }

    $this->messenger()->addStatus($this->t('Жалоба отклонена.'));
    $form_state->setRedirect('astro_moderation.reports', [], ['query' => ['status' => 'all']]);
  }

}
