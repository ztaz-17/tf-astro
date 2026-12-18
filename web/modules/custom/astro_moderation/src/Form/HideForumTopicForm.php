<?php

declare(strict_types=1);

namespace Drupal\astro_moderation\Form;

use Drupal\astro_moderation\Entity\ForumReportInterface;
use Drupal\astro_moderation\ModerationManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\node\NodeInterface;

/**
 * Форма «Скрыть тему?»: тема снимается с публикации (unpublish, status 0).
 */
final class HideForumTopicForm extends ForumActionFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'astro_moderation_hide_forum_topic_form';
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
      $form['warning'] = $this->notice($this->t('Тема не найдена: возможно, она уже удалена. Скрывать нечего.'));
      $form['actions'] = ['#type' => 'actions', 'cancel' => $this->cancelAction()];
      return $form;
    }
    if ($report->getStatus() !== ForumReportInterface::STATUS_NEW) {
      $form['warning'] = $this->notice($this->t('Эта жалоба уже закрыта. Обновите список.'));
      $form['actions'] = ['#type' => 'actions', 'cancel' => $this->cancelAction()];
      return $form;
    }
    if (!$topic->isPublished()) {
      $form['warning'] = $this->notice($this->t('Тема уже скрыта. Если её нужно вернуть, восстановите её из очереди жалоб.'));
      $form['actions'] = ['#type' => 'actions', 'cancel' => $this->cancelAction()];
      return $form;
    }

    $form['notice'] = $this->notice($this->t('Тема исчезнет из форума и станет недоступна для чтения. Автор получит уведомление с причиной, а решение попадёт в журнал модерации. Жалоба и остальные новые жалобы на эту тему закроются.'));

    $form['reason'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Причина скрытия'),
      '#description' => $this->t('Причина обязательна: автор увидит её в уведомлении, а запись останется в журнале.'),
      '#attributes' => [
        'placeholder' => $this->t('Например: тема не относится к форуму или нарушает правила сообщества.'),
        'required' => 'required',
        'aria-required' => 'true',
      ],
      '#rows' => 3,
      '#maxlength' => ModerationManagerInterface::MAX_TEXT_LENGTH,
    ];

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Скрыть тему'),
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
      $this->moderationManager->hideForumTopic($report, $reason);
    }
    catch (\InvalidArgumentException | \RuntimeException) {
      $form_state->setErrorByName('', $this->t('Не удалось выполнить действие. Попробуйте ещё раз.'));
      return;
    }

    $this->messenger()->addStatus($this->t('Тема скрыта. Автору отправлено уведомление.'));
    $form_state->setRedirect('astro_moderation.forum_reports', [], ['query' => ['status' => 'all']]);
  }

}
