<?php

declare(strict_types=1);

namespace Drupal\astro_contest\Form;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Url;
use Drupal\astro_contest\Service\ContestJuryManager;
use Drupal\astro_contest\Service\ContestManager;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Форма оценки работы жюри: баллы по критериям и обязательный комментарий.
 *
 * Оценка сохраняется в jury_evaluation (одна на работу и члена жюри).
 * Доступна только назначенному жюри/администратору, пока конкурс в
 * priem/golosovanie; после itogi/arkhiv страница показывает оценку только для
 * просмотра (форма не строится).
 */
final class JuryEvaluationForm extends DynamicFormBase {

  /**
   * Конструктор формы.
   */
  public function __construct(
    private readonly ContestManager $manager,
    private readonly ContestJuryManager $juryManager,
    private readonly AccountProxyInterface $accountProxy,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('astro_contest.manager'),
      $container->get('astro_contest.jury_manager'),
      $container->get('current_user'),
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function defaultFormId(): string {
    return 'astro_contest_jury_evaluation_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?NodeInterface $contest = NULL, ?NodeInterface $entry = NULL): array {
    if (!$contest instanceof NodeInterface || !$entry instanceof NodeInterface
      || !$this->manager->isContest($contest) || !$this->manager->isEntry($entry)) {
      return [];
    }
    if (!$this->manager->isJuryMember($contest, $this->accountProxy) || !$this->manager->juryOpen($contest)) {
      return [];
    }

    $jurorId = (int) $this->accountProxy->id();
    $criteria = $this->manager->criteria($contest);
    if ($criteria === []) {
      return [];
    }
    $existing = $this->juryManager->evaluationFor($entry, $jurorId);
    $existingScores = $existing ? $existing->getScores() : [];
    $maxTotal = $this->manager->criteriaMaxTotal($criteria);
    $initialTotal = 0;
    foreach ($criteria as $criterion) {
      $initialTotal += (int) ($existingScores[(int) $criterion['index']] ?? 0);
    }

    $form['#action'] = $this->manager->juryEntryUrl($contest, $entry);
    $form['#attributes']['class'][] = 'ast-jury-form';
    $form['#attributes']['class'][] = 'ast-card';
    $form['#attributes']['data-astro-jury-form'] = 'true';
    $form['#cache']['contexts'] = ['user'];
    $form['#cache']['max-age'] = 0;

    $form['body'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['ast-card__body']],
    ];
    $form['body']['criteria'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['ast-jury-criteria']],
      '#tree' => TRUE,
    ];
    foreach ($criteria as $criterion) {
      $index = (int) $criterion['index'];
      $max = (int) $criterion['max'];
      $form['body']['criteria'][$index] = [
        '#type' => 'number',
        '#title' => $criterion['title'],
        '#min' => 0,
        '#max' => $max,
        '#step' => 1,
        '#required' => TRUE,
        '#required_error' => $this->t('Поставьте оценку по критерию «@title».', ['@title' => $criterion['title']]),
        '#default_value' => $existingScores[$index] ?? '',
        '#field_suffix' => 'из ' . $max,
        '#attributes' => [
          'class' => ['ast-input', 'ast-jury-criterion__input'],
          'data-astro-jury-score' => '',
          'data-max' => (string) $max,
          'inputmode' => 'numeric',
        ],
        '#wrapper_attributes' => ['class' => ['ast-field', 'ast-jury-criterion']],
      ];
    }

    $form['body']['total'] = [
      '#type' => 'html_tag',
      '#tag' => 'div',
      '#value' => Markup::create('Итого: <span data-astro-jury-total>' . $initialTotal . '</span> из ' . $maxTotal),
      '#attributes' => [
        'class' => ['ast-jury-total'],
        'data-astro-jury-total-wrap' => 'true',
        'data-astro-jury-max' => (string) $maxTotal,
        'aria-live' => 'polite',
      ],
    ];

    $form['body']['comment'] = [
      '#type' => 'textarea',
      '#title' => 'Комментарий жюри',
      '#required' => TRUE,
      '#required_error' => 'Напишите комментарий к оценке: без него оценка не сохраняется.',
      '#rows' => 5,
      '#maxlength' => 5000,
      '#default_value' => $existing ? $existing->getComment() : '',
      '#description' => 'Коротко объясните оценку. Комментарий увидят организаторы; не указывайте личные данные.',
      '#attributes' => [
        'class' => ['ast-textarea'],
        'maxlength' => 5000,
        'placeholder' => 'Почему такая оценка? Что получилось, а что можно улучшить.',
      ],
      '#wrapper_attributes' => ['class' => ['ast-field']],
    ];

    $form['body']['note'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('Оценка сохранится и будет учтена в итогах. Изменить её можно до подведения итогов.'),
      '#attributes' => ['class' => ['ast-jury-form__note']],
    ];

    $form['body']['actions'] = [
      '#type' => 'actions',
      '#attributes' => ['class' => ['ast-jury-form__actions']],
    ];
    $form['body']['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => 'Сохранить оценку',
      '#button_type' => 'primary',
      '#attributes' => ['class' => ['ast-btn', 'ast-btn--primary']],
    ];
    $form['body']['actions']['cancel'] = [
      '#type' => 'link',
      '#title' => 'Отмена',
      '#url' => Url::fromRoute('astro_contest.jury', ['contest' => (int) $contest->id()]),
      '#attributes' => ['class' => ['ast-btn', 'ast-btn--ghost']],
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $args = $form_state->getBuildInfo()['args'] ?? [];
    $contest = $args[0] ?? NULL;
    $entry = $args[1] ?? NULL;
    if (!$contest instanceof NodeInterface || !$entry instanceof NodeInterface) {
      $form_state->setErrorByName('', $this->t('Не удалось определить работу. Обновите страницу.'));
      return;
    }
    $criteria = $this->manager->criteria($contest);
    $scores = $form_state->getValue('criteria');
    $scores = is_array($scores) ? $scores : [];
    foreach ($criteria as $criterion) {
      $index = (int) $criterion['index'];
      $max = (int) $criterion['max'];
      $raw = $scores[$index] ?? NULL;
      if ($raw === NULL || $raw === '' || !is_numeric($raw)) {
        $form_state->setErrorByName('criteria][' . $index, $this->t('Поставьте оценку по критерию «@title».', ['@title' => $criterion['title']]));
        continue;
      }
      if ((float) $raw != (int) $raw) {
        $form_state->setErrorByName('criteria][' . $index, $this->t('Балл по критерию «@title» должен быть целым числом.', ['@title' => $criterion['title']]));
        continue;
      }
      $value = (int) $raw;
      if ($value < 0 || $value > $max) {
        $form_state->setErrorByName('criteria][' . $index, $this->t('Балл по критерию «@title» должен быть от 0 до @max.', [
          '@title' => $criterion['title'],
          '@max' => $max,
        ]));
      }
    }

    $comment = trim((string) $form_state->getValue('comment'));
    if ($comment === '') {
      $form_state->setErrorByName('comment', $this->t('Напишите комментарий к оценке: без него оценка не сохраняется.'));
    }
    elseif (mb_strlen($comment, 'UTF-8') > 5000) {
      $form_state->setErrorByName('comment', $this->t('Комментарий слишком длинный: не больше 5000 знаков.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $args = $form_state->getBuildInfo()['args'] ?? [];
    $contest = $args[0] ?? NULL;
    $entry = $args[1] ?? NULL;
    if (!$contest instanceof NodeInterface || !$entry instanceof NodeInterface) {
      return;
    }
    $scores = $form_state->getValue('criteria');
    $scores = is_array($scores) ? $scores : [];
    $comment = (string) $form_state->getValue('comment');

    try {
      $this->juryManager->saveEvaluation($contest, $entry, (int) $this->accountProxy->id(), $scores, $comment);
    }
    catch (\InvalidArgumentException | \RuntimeException $e) {
      $this->messenger()->addError($e->getMessage());
      $form_state->setRebuild(TRUE);
      return;
    }
    catch (\Throwable $e) {
      \Drupal::logger('astro_contest')->error('Конкурс @cid: не удалось сохранить оценку жюри за работу @entry: @message', [
        '@cid' => $contest->id(),
        '@entry' => $entry->id(),
        '@message' => $e->getMessage(),
      ]);
      $this->messenger()->addError($this->t('Не удалось сохранить оценку. Попробуйте ещё раз.'));
      $form_state->setRebuild(TRUE);
      return;
    }

    $this->messenger()->addStatus($this->t('Оценка сохранена.'));
    $url = $this->manager->juryCabinetUrl($contest) . '#entry-' . (int) $entry->id();
    $response = new RedirectResponse($url, Response::HTTP_SEE_OTHER);
    $response->headers->set('Cache-Control', 'no-store, private');
    $form_state->setResponse($response);
  }

}
