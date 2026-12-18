<?php

declare(strict_types=1);

namespace Drupal\astro_contest\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\astro_contest\Entity\ContestVote;
use Drupal\astro_contest\Service\ContestManager;
use Drupal\astro_contest\Service\ContestVoteManager;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Изменение голоса модератором: выбор другой работы той же номинации.
 *
 * Доступно на /admin/community/contest-votes/{vote}/change. После сохранения
 * голос переносится, в журнал пишется contest_vote_changed, пользователь
 * получает уведомление.
 */
final class VoteChangeForm extends FormBase {

  /**
   * Конструктор формы.
   */
  public function __construct(
    private readonly ContestManager $manager,
    private readonly ContestVoteManager $voteManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('astro_contest.manager'),
      $container->get('astro_contest.vote_manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'astro_contest_vote_change_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?ContestVote $contest_vote = NULL): array {
    if (!$contest_vote instanceof ContestVote) {
      throw new NotFoundHttpException('Голос не найден.');
    }
    $vote = $contest_vote;
    $contest = $this->manager->loadContest($vote->getContestId());
    if ($contest === NULL) {
      throw new NotFoundHttpException('Конкурс не найден.');
    }

    $form['#attributes']['class'][] = 'ast-confirm-form';
    $form['#attributes']['class'][] = 'ast-vote-change-form';
    $form['#cache']['max-age'] = 0;

    $voter = $this->manager->loadUser($vote->getUserId());
    $voterName = $voter ? (string) $voter->getDisplayName() : ('Пользователь #' . $vote->getUserId());
    $nomination = $this->manager->termName($vote->getNominationId());
    $current = $this->manager->loadEntry($vote->getEntryId());
    $currentTitle = $current ? (string) $current->label() : ('#' . $vote->getEntryId());

    $form['summary'] = [
      '#type' => 'html_tag',
      '#tag' => 'div',
      '#value' => $this->t('<p>Пользователь: <strong>@user</strong></p><p>Номинация: @nomination</p><p>Сейчас голос за работу: «@entry»</p>', [
        '@user' => $voterName,
        '@nomination' => $nomination,
        '@entry' => $currentTitle,
      ]),
      '#attributes' => ['class' => ['ast-vote-change__summary']],
    ];

    $options = [];
    $entries = $this->manager->publishedEntries($contest, ['nomination' => $vote->getNominationId()]);
    foreach ($entries as $entry) {
      $eid = (int) $entry->id();
      if ($eid === $vote->getEntryId()) {
        continue;
      }
      $author = $this->manager->entryAuthor($entry);
      $options[(string) $eid] = (string) $entry->label() . ($author ? ' — ' . $author->getDisplayName() : '');
    }

    if ($options === []) {
      $form['empty'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('В этой номинации нет других опубликованных работ: голос можно только аннулировать.'),
        '#attributes' => ['class' => ['ast-empty__text']],
      ];
    }
    else {
      $form['entry'] = [
        '#type' => 'select',
        '#title' => 'Новая работа',
        '#options' => $options,
        '#required' => TRUE,
        '#required_error' => 'Выберите работу, на которую перенести голос.',
        '#empty_option' => 'Выберите работу',
        '#attributes' => ['class' => ['ast-select']],
        '#wrapper_attributes' => ['class' => ['ast-field']],
      ];
    }

    $form['actions'] = [
      '#type' => 'actions',
      '#attributes' => ['class' => ['ast-form-actions']],
    ];
    if ($options !== []) {
      $form['actions']['submit'] = [
        '#type' => 'submit',
        '#value' => 'Сохранить голос',
        '#button_type' => 'primary',
        '#attributes' => ['class' => ['ast-btn', 'ast-btn--primary']],
      ];
    }
    $form['actions']['cancel'] = [
      '#type' => 'link',
      '#title' => 'Отмена',
      '#url' => $this->votesUrl($vote->getContestId()),
      '#attributes' => ['class' => ['ast-btn', 'ast-btn--ghost']],
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $vote = $this->voteFromState($form_state);
    if ($vote === NULL) {
      $form_state->setErrorByName('', $this->t('Голос не найден. Обновите страницу.'));
      return;
    }
    $selected = $form_state->getValue('entry');
    if ($selected === NULL || $selected === '' || !is_numeric($selected)) {
      $form_state->setErrorByName('entry', $this->t('Выберите работу, на которую перенести голос.'));
      return;
    }
    if ((int) $selected === $vote->getEntryId()) {
      $form_state->setErrorByName('entry', $this->t('Эта работа уже выбрана в голосе.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $vote = $this->voteFromState($form_state);
    if ($vote === NULL) {
      return;
    }
    $selected = (int) $form_state->getValue('entry');
    try {
      $result = $this->voteManager->adminChangeVote($vote, $selected);
    }
    catch (\InvalidArgumentException | \RuntimeException $e) {
      $this->messenger()->addError($e->getMessage());
      $form_state->setRebuild(TRUE);
      return;
    }
    catch (\Throwable $e) {
      \Drupal::logger('astro_contest')->error('Не удалось изменить голос @id: @message', [
        '@id' => $vote->id(),
        '@message' => $e->getMessage(),
      ]);
      $this->messenger()->addError($this->t('Не удалось изменить голос. Попробуйте ещё раз.'));
      $form_state->setRebuild(TRUE);
      return;
    }

    $this->messenger()->addStatus($this->t('Голос изменён. В журнал модерации добавлена запись.'));
    $response = new RedirectResponse($this->votesUrl($vote->getContestId())->toString(), Response::HTTP_SEE_OTHER);
    $response->headers->set('Cache-Control', 'no-store, private');
    $form_state->setResponse($response);
  }

  /**
   * Достаёт голос из параметров маршрута.
   */
  private function voteFromState(FormStateInterface $form_state): ?ContestVote {
    $args = $form_state->getBuildInfo()['args'] ?? [];
    $vote = $args[0] ?? NULL;
    return $vote instanceof ContestVote ? $vote : NULL;
  }

  /**
   * URL списка голосов конкурса.
   */
  private function votesUrl(int $contestId): Url {
    return Url::fromRoute('astro_contest.votes', [], ['query' => ['contest' => $contestId]]);
  }

}
