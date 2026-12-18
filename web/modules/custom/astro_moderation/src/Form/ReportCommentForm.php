<?php

declare(strict_types=1);

namespace Drupal\astro_moderation\Form;

use Drupal\astro_moderation\ModerationManagerInterface;
use Drupal\comment\CommentInterface;
use Drupal\Component\Utility\Html;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Форма жалобы на комментарий (/comment/{comment}/report).
 *
 * Причины и тексты синхронизированы с stage5_data.json (moderation.report,
 * moderation.reasons). Причина обязательна; для «Другое» обязательно
 * пояснение. Одна новая жалоба пользователя на комментарий: повторная
 * отправка блокируется до решения модератора. На свой и скрытый
 * комментарий пожаловаться нельзя - форма показывает понятное сообщение.
 */
final class ReportCommentForm extends FormBase {

  /**
   * Конструктор формы.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ModerationManagerInterface $moderationManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('astro_moderation.manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'astro_moderation_report_comment_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $comment = $this->getComment();
    $uid = (int) $this->currentUser()->id();

    $form['#attributes']['class'][] = 'astro-moderation-form';
    $form['#attached']['library'][] = 'astro_moderation/moderation';

    $data = $this->moderationManager->getCommentData($comment, 300);
    $title = $data['node_title'] !== '' ? $data['node_title'] : 'обсуждение';

    $form['intro'] = [
      '#markup' => '<p>' . $this->t('Расскажите, что не так с комментарием. Модератор проверит жалобу и примет решение.') . '</p>',
    ];

    $summary = '<p class="astro-moderation__quote-label">' . $this->t('Комментарий') . '</p>';
    $summary .= '<p class="astro-moderation__comment-meta">' . $this->t('Автор комментария: @author', [
      '@author' => $data['author_name'],
    ]) . ' <span aria-hidden="true">·</span> ' . $this->t('Материал: @title', [
      '@title' => $title,
    ]) . '</p>';
    if ($data['excerpt'] !== '') {
      $summary .= '<blockquote class="astro-moderation__excerpt">' . Html::escape($data['excerpt']) . '</blockquote>';
    }
    $form['summary'] = ['#markup' => $summary];

    $backUrl = $data['url'] ?? Url::fromRoute('<front>');
    $commentId = (int) $comment->id();

    if ($this->moderationManager->isCommentDeleted($commentId)) {
      $form['warning'] = $this->notice($this->t('Комментарий уже удалён, жалоба не нужна.'));
    }
    elseif ((int) $comment->getOwnerId() === $uid && $uid > 0) {
      $form['warning'] = $this->notice($this->t('На свой комментарий жаловаться нельзя.'));
    }
    elseif (!$comment->isPublished()) {
      $form['warning'] = $this->notice($this->t('Комментарий уже скрыт модератором, жалоба не нужна.'));
    }
    elseif ($this->moderationManager->hasPendingReport($commentId, $uid)) {
      $form['warning'] = $this->notice($this->t('Вы уже жаловались на этот комментарий. Модератор проверит его.'));
    }
    else {
      $form['reason'] = [
        '#type' => 'select',
        '#title' => $this->t('Причина жалобы'),
        '#options' => $this->moderationManager->getReasonOptions(),
        '#empty_option' => $this->t('Выберите причину'),
        '#attributes' => [
          'required' => 'required',
          'aria-required' => 'true',
        ],
      ];

      // Описания причин: помогают выбрать подходящую, не раздувая список option.
      $descriptions = $this->moderationManager->getReasonDescriptions();
      $reasonsInfo = '<details class="astro-moderation__reasons"><summary>' . $this->t('Описание причин') . '</summary><ul>';
      foreach ($this->moderationManager->getReasonOptions() as $key => $label) {
        $description = $descriptions[$key] ?? '';
        $reasonsInfo .= '<li><strong>' . Html::escape($label) . '</strong>';
        if ($description !== '') {
          $reasonsInfo .= ' - ' . Html::escape($description);
        }
        $reasonsInfo .= '</li>';
      }
      $reasonsInfo .= '</ul></details>';
      $form['reason_help'] = ['#markup' => $reasonsInfo];

      $form['details'] = [
        '#type' => 'textarea',
        '#title' => $this->t('Комментарий к жалобе'),
        '#description' => $this->t('Необязательно, кроме причины «Другое». Текст виден только модераторам.'),
        '#attributes' => [
          'placeholder' => $this->t('Что именно нарушает правила? Если выбрали «Другое» или хотите что-то уточнить, напишите здесь.'),
        ],
        '#rows' => 4,
        '#maxlength' => ModerationManagerInterface::MAX_TEXT_LENGTH,
      ];
    }

    $form['rules'] = [
      '#markup' => '<p class="astro-moderation__hint">' . $this->t('Правила общения собраны в разделе <a href=":url">@title</a>.', [
        ':url' => Url::fromUserInput('/rules')->toString(),
        '@title' => $this->t('Правила сообщества'),
      ]) . '</p>',
    ];

    $form['actions'] = ['#type' => 'actions'];
    if (isset($form['reason'])) {
      $form['actions']['submit'] = [
        '#type' => 'submit',
        '#value' => $this->t('Отправить жалобу'),
        '#button_type' => 'primary',
      ];
    }
    $form['actions']['cancel'] = [
      '#type' => 'link',
      '#title' => $this->t('Вернуться к обсуждению'),
      '#url' => $backUrl,
      '#attributes' => ['class' => ['button']],
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $comment = $this->getComment();
    $uid = (int) $this->currentUser()->id();

    if ($this->moderationManager->isCommentDeleted((int) $comment->id())) {
      $form_state->setErrorByName('', $this->t('Комментарий уже удалён, жалоба не нужна.'));
      return;
    }
    if ((int) $comment->getOwnerId() === $uid && $uid > 0) {
      $form_state->setErrorByName('', $this->t('На свой комментарий жаловаться нельзя.'));
      return;
    }
    if (!$comment->isPublished()) {
      $form_state->setErrorByName('', $this->t('Комментарий уже скрыт модератором, жалоба не нужна.'));
      return;
    }
    if ($this->moderationManager->hasPendingReport((int) $comment->id(), $uid)) {
      $form_state->setErrorByName('', $this->t('Вы уже жаловались на этот комментарий. Модератор проверит его.'));
      return;
    }

    $reason = trim((string) $form_state->getValue('reason'));
    if ($reason === '') {
      $form_state->setErrorByName('reason', $this->t('Выберите причину жалобы.'));
    }
    elseif (!isset($this->moderationManager->getReasonOptions()[$reason])) {
      $form_state->setErrorByName('reason', $this->t('Выберите причину из списка.'));
    }

    $details = trim((string) $form_state->getValue('details'));
    if ($reason !== '' && $this->moderationManager->isNoteRequired($reason) && $details === '') {
      $form_state->setErrorByName('details', $this->t('Опишите ситуацию: для причины «Другое» нужен комментарий.'));
    }
    elseif (mb_strlen($details) > ModerationManagerInterface::MAX_TEXT_LENGTH) {
      $form_state->setErrorByName('details', $this->t('Текст жалобы не должен превышать @max символов.', [
        '@max' => ModerationManagerInterface::MAX_TEXT_LENGTH,
      ]));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $comment = $this->getComment();
    $uid = (int) $this->currentUser()->id();
    $reason = trim((string) $form_state->getValue('reason'));
    $details = trim((string) $form_state->getValue('details'));

    try {
      $this->moderationManager->createReport($comment, $uid, $reason, $details);
    }
    catch (\InvalidArgumentException | \RuntimeException $e) {
      $form_state->setErrorByName('', $this->t('@message', ['@message' => $e->getMessage()]));
      return;
    }

    $this->messenger()->addStatus($this->t('Жалоба отправлена. Модератор проверит комментарий.'));
    $data = $this->moderationManager->getCommentData($comment, 0);
    $form_state->setRedirectUrl($data['url'] ?? Url::fromRoute('<front>'));
  }

  /**
   * Загружает комментарий из параметра маршрута.
   */
  private function getComment(): CommentInterface {
    $parameter = $this->getRouteMatch()->getParameter('comment');
    if ($parameter instanceof CommentInterface) {
      return $parameter;
    }
    if ($parameter !== NULL) {
      $comment = $this->entityTypeManager->getStorage('comment')->load($parameter);
      if ($comment instanceof CommentInterface) {
        return $comment;
      }
    }

    throw new NotFoundHttpException();
  }

  /**
   * Понятное сообщение-предупреждение в форме.
   */
  private function notice(\Drupal\Core\StringTranslation\TranslatableMarkup|string $text): array {
    return [
      '#markup' => '<p class="astro-moderation__notice">' . $text . '</p>',
    ];
  }

}
