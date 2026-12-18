<?php

declare(strict_types=1);

namespace Drupal\astro_contest\Form;

use Drupal\Core\Form\FormStateInterface;
use Drupal\astro_contest\Service\ContestManager;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Панель модератора на странице конкурса: «Опубликовать итоги» и «В архив».
 *
 * Две кнопки одной формы с CSRF-токеном Form API. Статус меняется только
 * вперёд: итоги можно опубликовать из priem/golosovanie, в архив - из любого
 * статуса, кроме архива. Каждое действие пишется в журнал модерации.
 */
final class ContestStageForm extends DynamicFormBase {

  /**
   * Конструктор формы.
   */
  public function __construct(
    private readonly ContestManager $manager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('astro_contest.manager'));
  }

  /**
   * {@inheritdoc}
   */
  protected function defaultFormId(): string {
    return 'astro_contest_stage_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?NodeInterface $contest = NULL): array {
    if (!$contest instanceof NodeInterface || !$this->manager->isContest($contest)) {
      return [];
    }
    $status = $this->manager->contestStatus($contest);
    $form['#action'] = $this->manager->contestUrl($contest);
    $form['#attributes']['class'][] = 'ast-contest-mod__form';
    $form['#attributes']['data-astro-stage-form'] = 'true';
    $form['#cache']['max-age'] = 0;

    $form['actions'] = [
      '#type' => 'actions',
      '#attributes' => ['class' => ['ast-contest-mod__stage-actions']],
    ];
    if (!in_array($status, ['itogi', 'arkhiv'], TRUE)) {
      $form['actions']['publish_results'] = [
        '#type' => 'submit',
        '#value' => 'Опубликовать итоги',
        '#button_type' => 'primary',
        '#attributes' => ['class' => ['ast-btn', 'ast-btn--primary']],
      ];
    }
    if ($status !== 'arkhiv') {
      $form['actions']['archive'] = [
        '#type' => 'submit',
        '#value' => 'В архив',
        '#button_type' => 'secondary',
        '#attributes' => ['class' => ['ast-btn', 'ast-btn--secondary']],
      ];
    }
    if (empty($form['actions']['publish_results']) && empty($form['actions']['archive'])) {
      $form['note'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('Конкурс в архиве: итоги опубликованы, работы и результаты остаются доступны.'),
        '#attributes' => ['class' => ['ast-contest-mod__note']],
      ];
    }

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $trigger = $form_state->getTriggeringElement();
    $parents = is_array($trigger) ? ($trigger['#parents'] ?? []) : [];
    $action = end($parents);
    $args = $form_state->getBuildInfo()['args'] ?? [];
    $contest = $args[0] ?? NULL;
    if (!$contest instanceof NodeInterface || !$this->manager->isContest($contest)) {
      $form_state->setErrorByName('', $this->t('Не удалось определить конкурс. Обновите страницу.'));
      return;
    }
    $status = $this->manager->contestStatus($contest);
    if ($action === 'publish_results' && in_array($status, ['itogi', 'arkhiv'], TRUE)) {
      $form_state->setErrorByName('', $this->t('Итоги уже опубликованы.'));
    }
    elseif ($action === 'archive' && $status === 'arkhiv') {
      $form_state->setErrorByName('', $this->t('Конкурс уже в архиве.'));
    }
    elseif (!in_array($action, ['publish_results', 'archive'], TRUE)) {
      $form_state->setErrorByName('', $this->t('Не удалось определить действие. Обновите страницу.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $args = $form_state->getBuildInfo()['args'] ?? [];
    $contest = $args[0] ?? NULL;
    if (!$contest instanceof NodeInterface || !$this->manager->isContest($contest)) {
      return;
    }
    $trigger = $form_state->getTriggeringElement();
    $parents = is_array($trigger) ? ($trigger['#parents'] ?? []) : [];
    $action = end($parents);

    if ($action === 'publish_results') {
      $this->manager->setContestStatus($contest, 'itogi', 'Итоги конкурса опубликованы');
      $this->messenger()->addStatus($this->t('Итоги конкурса опубликованы. Работы и результаты видны на странице конкурса.'));
    }
    elseif ($action === 'archive') {
      $this->manager->setContestStatus($contest, 'arkhiv', 'Конкурс переведён в архив');
      $this->messenger()->addStatus($this->t('Конкурс переведён в архив. Работы и итоги сохранены.'));
    }

    $url = $this->manager->contestUrl($contest, [], 'results');
    $response = new RedirectResponse($url, Response::HTTP_SEE_OTHER);
    $response->headers->set('Cache-Control', 'no-store, private');
    $form_state->setResponse($response);
  }

}
