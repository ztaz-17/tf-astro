<?php

declare(strict_types=1);

namespace Drupal\astro_moderation\Form;

use Drupal\astro_moderation\ModerationManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Форма подтверждения блокировки автора из очереди жалоб.
 *
 * Блокирует пользователя (user.status = 0, blocked), пишет запись
 * user_blocked в журнал и уведомляет автора. Администраторов и самого
 * модератора блокировать нельзя.
 */
final class BlockUserForm extends FormBase {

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
    return 'astro_moderation_block_user_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $user = $this->getTargetUser();
    $form['#attributes']['class'][] = 'astro-moderation-form';
    $form['#attached']['library'][] = 'astro_moderation/moderation';

    $name = trim((string) $user->getDisplayName());
    $form['summary'] = [
      '#markup' => '<p class="astro-moderation__quote-label">' . $this->t('Автор') . '</p>'
        . '<p><strong>' . htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</strong>'
        . ' <span class="astro-moderation__meta-label">#' . (int) $user->id() . '</span></p>',
    ];

    if ((int) $user->id() === (int) $this->currentUser()->id()) {
      $form['warning'] = $this->notice($this->t('Нельзя заблокировать самого себя.'));
    }
    elseif ((int) $user->id() === 1 || $user->hasRole('administrator')) {
      $form['warning'] = $this->notice($this->t('Нельзя заблокировать администратора.'));
    }
    elseif (!$user->isActive()) {
      $form['warning'] = $this->notice($this->t('Пользователь уже заблокирован.'));
    }
    else {
      $form['notice'] = $this->notice($this->t('Автор @name будет заблокирован: вход на сайт и отправка сообщений станут недоступны. Контент останется на месте. Запись попадёт в журнал модерации, автор получит уведомление.', [
        '@name' => $name,
      ]));

      $form['reason'] = [
        '#type' => 'textarea',
        '#title' => $this->t('Причина блокировки'),
        '#description' => $this->t('Необязательно. Попадёт в журнал модерации и уведомление автору; если пусто - «Блокировка модератором».'),
        '#attributes' => [
          'placeholder' => $this->t('Например: систематические оскорбления участников обсуждения.'),
        ],
        '#rows' => 3,
        '#maxlength' => ModerationManagerInterface::MAX_TEXT_LENGTH,
      ];
    }

    $form['actions'] = ['#type' => 'actions'];
    if (isset($form['reason'])) {
      $form['actions']['submit'] = [
        '#type' => 'submit',
        '#value' => $this->t('Заблокировать автора'),
        '#button_type' => 'primary',
      ];
    }
    $form['actions']['cancel'] = [
      '#type' => 'link',
      '#title' => $this->t('Отмена'),
      '#url' => $this->queueUrl(),
      '#attributes' => ['class' => ['button']],
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $reason = trim((string) $form_state->getValue('reason'));
    if (mb_strlen($reason) > ModerationManagerInterface::MAX_TEXT_LENGTH) {
      $form_state->setErrorByName('reason', $this->t('Причина блокировки не должна превышать @max символов.', [
        '@max' => ModerationManagerInterface::MAX_TEXT_LENGTH,
      ]));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $user = $this->getTargetUser();
    $reason = trim((string) $form_state->getValue('reason'));

    try {
      $this->moderationManager->blockUser((int) $user->id(), $reason);
    }
    catch (\InvalidArgumentException | \RuntimeException $e) {
      $form_state->setErrorByName('', $this->t('@message', ['@message' => $e->getMessage()]));
      return;
    }

    $this->messenger()->addStatus($this->t('Пользователь @name заблокирован.', [
      '@name' => trim((string) $user->getDisplayName()),
    ]));
    $source = $this->getSource();
    if ($source === 'forum') {
      $form_state->setRedirect('astro_moderation.forum_reports', [], ['query' => ['status' => 'all']]);
    }
    elseif ($source === 'contest') {
      $form_state->setRedirect('astro_moderation.contest_reports', [], ['query' => ['status' => 'all']]);
    }
    else {
      $form_state->setRedirect('astro_moderation.reports', [], ['query' => ['status' => 'all']]);
    }
  }

  /**
   * Загружает пользователя из параметра маршрута.
   */
  private function getTargetUser(): UserInterface {
    $parameter = $this->getRouteMatch()->getParameter('user');
    if ($parameter instanceof UserInterface) {
      return $parameter;
    }
    if ($parameter !== NULL) {
      $user = $this->entityTypeManager->getStorage('user')->load($parameter);
      if ($user instanceof UserInterface) {
        return $user;
      }
    }

    throw new NotFoundHttpException();
  }

  /**
   * Откуда пришёл модератор: comments или forum.
   */
  private function getSource(): string {
    $source = (string) $this->getRequest()->query->get('source', 'comments');

    return in_array($source, ['forum', 'contest'], TRUE) ? $source : 'comments';
  }

  /**
   * Ссылка возврата в исходную очередь жалоб.
   */
  private function queueUrl(): Url {
    if ($this->getSource() === 'forum') {
      return Url::fromRoute('astro_moderation.forum_reports', [], ['query' => ['status' => 'all']]);
    }
    if ($this->getSource() === 'contest') {
      return Url::fromRoute('astro_moderation.contest_reports', [], ['query' => ['status' => 'all']]);
    }

    return Url::fromRoute('astro_moderation.reports', [], ['query' => ['status' => 'all']]);
  }

  /**
   * Понятное сообщение-предупреждение в форме.
   */
  private function notice(string|\Drupal\Core\StringTranslation\TranslatableMarkup $text): array {
    return [
      '#markup' => '<p class="astro-moderation__notice">' . $text . '</p>',
    ];
  }

}
