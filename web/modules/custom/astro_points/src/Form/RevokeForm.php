<?php

declare(strict_types=1);

namespace Drupal\astro_points\Form;

use Drupal\astro_points\PointTransactionInterface;
use Drupal\astro_points\PointsManager;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Подтверждение отзыва транзакции баллов.
 */
final class RevokeForm extends ConfirmFormBase {

  /**
   * Транзакция, которую отзывают.
   */
  private ?PointTransactionInterface $transaction = NULL;

  /**
   * Конструктор формы.
   */
  public function __construct(
    private readonly PointsManager $pointsManager,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('astro_points.manager'),
      $container->get('entity_type.manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'astro_points_revoke_form';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): TranslatableMarkup {
    $transaction = $this->getTransaction();

    return $this->t('Отозвать транзакцию #@id на @points баллов?', [
      '@id' => $transaction->id(),
      '@points' => $transaction->getPoints(),
    ]);
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): TranslatableMarkup {
    $transaction = $this->getTransaction();
    $user = $transaction->get('uid')->entity;
    $userLabel = $user !== NULL
      ? (string) $user->getDisplayName()
      : (string) $this->t('пользователь @uid', ['@uid' => $transaction->getUserId()]);

    return $this->t('Баллы будут списаны с пользователя @user, транзакция останется в журнале с пометкой «отозвана». Действие: @action.', [
      '@user' => $userLabel,
      '@action' => $transaction->getAction(),
    ]);
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return Url::fromRoute('astro_points.transaction.collection');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): TranslatableMarkup {
    return $this->t('Отозвать');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelText(): TranslatableMarkup {
    return $this->t('Отмена');
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $transaction = $this->getTransaction();
    if ($transaction->isRevoked() || $transaction->getPoints() <= 0) {
      throw new NotFoundHttpException('Транзакция уже отозвана или не может быть отозвана.');
    }

    $form = parent::buildForm($form, $form_state);

    $form['message'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Причина отзыва'),
      '#description' => $this->t('Попадёт в журнал транзакций.'),
      '#required' => TRUE,
      '#rows' => 3,
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $message = trim((string) $form_state->getValue('message'));
    $transaction = $this->getTransaction();

    try {
      $this->pointsManager->revoke((int) $transaction->id(), $message);
    }
    catch (\InvalidArgumentException $e) {
      $form_state->setErrorByName('message', $e->getMessage());
      return;
    }

    $this->messenger()->addStatus($this->t('Транзакция #@id отозвана, баллы списаны.', ['@id' => $transaction->id()]));
    $form_state->setRedirect('astro_points.transaction.collection');
  }

  /**
   * Загружает транзакцию из параметра маршрута.
   */
  private function getTransaction(): PointTransactionInterface {
    if ($this->transaction === NULL) {
      $parameter = $this->getRouteMatch()->getParameter('point_transaction');
      $transaction = $parameter instanceof PointTransactionInterface
        ? $parameter
        : ($parameter !== NULL ? $this->entityTypeManager->getStorage('point_transaction')->load($parameter) : NULL);
      if (!$transaction instanceof PointTransactionInterface) {
        throw new NotFoundHttpException();
      }
      $this->transaction = $transaction;
    }

    return $this->transaction;
  }

}
