<?php

declare(strict_types=1);

namespace Drupal\astro_moderation\Form;

use Drupal\astro_moderation\Entity\ForumReportInterface;
use Drupal\astro_moderation\ModerationManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\node\NodeInterface;

/**
 * Форма «Восстановить тему?»: тема снова публикуется (publish, status 1).
 */
final class RestoreForumTopicForm extends ForumActionFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'astro_moderation_restore_forum_topic_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $report = $this->getReport();
    $this->prepareForm($form);
    $form['summary'] = ['#markup' => $this->reportSummary($report)];

    $topic = $report->getTopic();
    if (!$topic instanceof NodeInterface || $topic->bundle() !== 'forum_topic') {
      $form['warning'] = $this->notice($this->t('Тема не найдена: возможно, она уже удалена. Восстанавливать нечего.'));
      $form['actions'] = ['#type' => 'actions', 'cancel' => $this->cancelAction()];
      return $form;
    }
    if ($topic->isPublished()) {
      $form['warning'] = $this->notice($this->t('Тема уже опубликована.'));
      $form['actions'] = ['#type' => 'actions', 'cancel' => $this->cancelAction()];
      return $form;
    }

    if ($report->getStatus() === ForumReportInterface::STATUS_REJECTED) {
      $form['notice'] = $this->notice($this->t('Тема снова появится на форуме. Жалоба уже отклонена, её статус останется «Отклонена»; восстановление попадёт в журнал модерации, автор получит уведомление.'));
    }
    else {
      $form['notice'] = $this->notice($this->t('Тема снова появится на форуме. Автор получит уведомление, а решение попадёт в журнал модерации.'));
    }

    $form['reason'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Причина восстановления'),
      '#description' => $this->t('Необязательно. Пригодится в журнале модерации.'),
      '#attributes' => [
        'placeholder' => $this->t('Например: жалоба на тему оказалась необоснованной.'),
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
      $this->moderationManager->restoreForumTopic($report, $reason);
    }
    catch (\InvalidArgumentException | \RuntimeException) {
      $form_state->setErrorByName('', $this->t('Не удалось выполнить действие. Попробуйте ещё раз.'));
      return;
    }

    $this->messenger()->addStatus($this->t('Тема восстановлена. Автору отправлено уведомление.'));
    $form_state->setRedirect('astro_moderation.forum_reports', [], ['query' => ['status' => 'all']]);
  }

}
