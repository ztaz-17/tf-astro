<?php

declare(strict_types=1);

namespace Drupal\astro_moderation\Form;

use Drupal\astro_moderation\ModerationManagerInterface;
use Drupal\Component\Utility\Html;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Форма жалобы на тему форума (/forum/topic/{node}/report).
 *
 * Причины те же, что у жалоб на комментарии; для «Другое» обязательно
 * пояснение. На свою, скрытую или уже отмеченную жалобой тему пожаловаться
 * нельзя - форма показывает понятное сообщение.
 */
final class ReportForumTopicForm extends FormBase {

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
    return 'astro_moderation_report_forum_topic_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $topic = $this->getTopic();
    $uid = (int) $this->currentUser()->id();

    $form['#attributes']['class'][] = 'astro-moderation-form';
    $form['#attached']['library'][] = 'astro_moderation/moderation';

    $data = $this->moderationManager->getForumTopicData($topic, 300);
    $topicId = (int) $topic->id();
    $backUrl = $data['url'] ?? Url::fromRoute('<front>');

    $summary = '<p class="astro-moderation__quote-label">' . $this->t('Тема форума') . '</p>';
    $summary .= '<p class="astro-moderation__comment-meta"><strong>' . Html::escape($data['title']) . '</strong></p>';
    $meta = $this->t('Автор темы: @author', ['@author' => $data['author_name']]);
    if ($data['category'] !== '') {
      $meta .= ' <span aria-hidden="true">·</span> ' . $this->t('Форум: @category', ['@category' => $data['category']]);
    }
    $meta .= ' <span aria-hidden="true">·</span> ' . $this->dateFormatter()->format($data['created'], 'astro_date_datetime');
    $summary .= '<p class="astro-moderation__comment-meta">' . $meta . '</p>';
    if ($data['published'] && $data['excerpt'] !== '') {
      $summary .= '<blockquote class="astro-moderation__excerpt">' . Html::escape($data['excerpt']) . '</blockquote>';
    }
    $form['summary'] = ['#markup' => $summary];

    if ((int) $topic->getOwnerId() === $uid && $uid > 0) {
      $form['warning'] = $this->notice($this->t('На свою тему жаловаться нельзя.'));
    }
    elseif (!$topic->isPublished()) {
      $form['warning'] = $this->notice($this->t('Тема уже скрыта модератором, жалоба не нужна.'));
    }
    elseif ($this->moderationManager->hasPendingForumReport($topicId, $uid)) {
      $form['warning'] = $this->notice($this->t('Вы уже жаловались на эту тему. Модератор проверит её.'));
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
      '#title' => $this->t('Вернуться к теме'),
      '#url' => $backUrl,
      '#attributes' => ['class' => ['button']],
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $topic = $this->getTopic();
    $uid = (int) $this->currentUser()->id();

    if ((int) $topic->getOwnerId() === $uid && $uid > 0) {
      $form_state->setErrorByName('', $this->t('На свою тему жаловаться нельзя.'));
      return;
    }
    if (!$topic->isPublished()) {
      $form_state->setErrorByName('', $this->t('Тема уже скрыта модератором, жалоба не нужна.'));
      return;
    }
    if ($this->moderationManager->hasPendingForumReport((int) $topic->id(), $uid)) {
      $form_state->setErrorByName('', $this->t('Вы уже жаловались на эту тему. Модератор проверит её.'));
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
    $topic = $this->getTopic();
    $uid = (int) $this->currentUser()->id();
    $reason = trim((string) $form_state->getValue('reason'));
    $details = trim((string) $form_state->getValue('details'));

    try {
      $this->moderationManager->createForumReport($topic, $uid, $reason, $details);
    }
    catch (\InvalidArgumentException | \RuntimeException $e) {
      $form_state->setErrorByName('', $this->t('@message', ['@message' => $e->getMessage()]));
      return;
    }

    $this->messenger()->addStatus($this->t('Жалоба отправлена. Модератор проверит тему.'));
    $data = $this->moderationManager->getForumTopicData($topic, 0);
    $form_state->setRedirectUrl($data['url'] ?? Url::fromRoute('<front>'));
  }

  /**
   * Загружает тему из параметра маршрута.
   */
  private function getTopic(): NodeInterface {
    $parameter = $this->getRouteMatch()->getParameter('node');
    if ($parameter instanceof NodeInterface) {
      $topic = $parameter;
    }
    elseif ($parameter !== NULL) {
      $topic = $this->entityTypeManager->getStorage('node')->load($parameter);
    }
    else {
      $topic = NULL;
    }
    if (!$topic instanceof NodeInterface || $topic->bundle() !== 'forum_topic') {
      throw new NotFoundHttpException();
    }

    return $topic;
  }

  /**
   * Понятное сообщение-предупреждение в форме.
   */
  private function notice(\Drupal\Core\StringTranslation\TranslatableMarkup|string $text): array {
    return [
      '#markup' => '<p class="astro-moderation__notice">' . $text . '</p>',
    ];
  }

  /**
   * Форматтер даты.
   */
  private function dateFormatter(): \Drupal\Core\Datetime\DateFormatterInterface {
    return \Drupal::service('date.formatter');
  }

}
