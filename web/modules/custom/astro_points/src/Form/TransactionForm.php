<?php

declare(strict_types=1);

namespace Drupal\astro_points\Form;

use Drupal\astro_points\PointsManager;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Форма ручного начисления и списания баллов.
 *
 * Создаёт транзакцию с действием «manual»; суточные лимиты не применяются.
 */
final class TransactionForm extends FormBase {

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
    return 'astro_points_transaction_add_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['help'] = [
      '#markup' => '<p>' . $this->t('Ручная корректировка создаёт транзакцию с действием «manual» и записью в журнале. Суточные лимиты к ней не применяются.') . '</p>',
    ];

    $form['uid'] = [
      '#type' => 'entity_autocomplete',
      '#title' => $this->t('Пользователь'),
      '#target_type' => 'user',
      '#selection_settings' => ['include_anonymous' => FALSE],
      '#required' => TRUE,
      '#description' => $this->t('Начните вводить логин или имя пользователя.'),
    ];

    $form['points'] = [
      '#type' => 'number',
      '#title' => $this->t('Баллы'),
      '#description' => $this->t('Положительное число — начислить, отрицательное — списать. Ноль недопустим.'),
      '#required' => TRUE,
      '#step' => 1,
    ];

    $form['message'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Комментарий'),
      '#description' => $this->t('Причина ручной корректировки, попадёт в журнал транзакций.'),
      '#required' => TRUE,
      '#rows' => 3,
    ];

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Выполнить'),
      '#button_type' => 'primary',
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);

    $rawPoints = (string) $form_state->getValue('points');
    if (!preg_match('/^-?\d+$/', $rawPoints)) {
      $form_state->setErrorByName('points', $this->t('Введите целое число, отличное от нуля.'));
    }
    elseif ((int) $rawPoints === 0) {
      $form_state->setErrorByName('points', $this->t('Ноль баллов недопустим.'));
    }

    $uid = $this->extractUserId($form_state->getValue('uid'));
    if ($uid <= 0 || $this->entityTypeManager->getStorage('user')->load($uid) === NULL) {
      $form_state->setErrorByName('uid', $this->t('Выберите существующего пользователя.'));
    }

    if (trim((string) $form_state->getValue('message')) === '') {
      $form_state->setErrorByName('message', $this->t('Укажите причину корректировки.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $uid = $this->extractUserId($form_state->getValue('uid'));
    $points = (int) $form_state->getValue('points');
    $message = trim((string) $form_state->getValue('message'));

    try {
      $transaction = $this->pointsManager->award($uid, 'manual', $points, NULL, NULL, $message);
    }
    catch (\InvalidArgumentException $e) {
      $form_state->setErrorByName('uid', $e->getMessage());
      return;
    }

    if ($transaction === NULL) {
      $this->messenger()->addError($this->t('Транзакция не создана: проверьте количество баллов и настройки.'));
      return;
    }

    if ($points > 0) {
      $this->messenger()->addStatus($this->t('Пользователю @uid начислено @points баллов. Транзакция #@id создана.', [
        '@uid' => $uid,
        '@points' => $points,
        '@id' => $transaction->id(),
      ]));
    }
    else {
      $this->messenger()->addStatus($this->t('С пользователя @uid списано @points баллов. Транзакция #@id создана.', [
        '@uid' => $uid,
        '@points' => abs($points),
        '@id' => $transaction->id(),
      ]));
    }

    $form_state->setRedirect('astro_points.transaction.collection');
  }

  /**
   * Достаёт ID пользователя из значения entity_autocomplete.
   */
  private function extractUserId(mixed $value): int {
    if (is_array($value)) {
      $value = reset($value);
    }
    if (is_int($value)) {
      return $value;
    }
    $value = trim((string) $value);
    if ($value === '') {
      return 0;
    }
    if (preg_match('/\((\d+)\)$/', $value, $matches)) {
      return (int) $matches[1];
    }

    return (int) $value;
  }

}
