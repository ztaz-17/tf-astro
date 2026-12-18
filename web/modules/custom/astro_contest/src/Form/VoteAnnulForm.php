<?php

declare(strict_types=1);

namespace Drupal\astro_contest\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\astro_contest\Entity\ContestVote;
use Drupal\astro_contest\Service\ContestManager;
use Drupal\astro_contest\Service\ContestVoteManager;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Подтверждение аннулирования голоса модератором.
 *
 * Спрашивает подтверждение, удаляет голос, пишет конкурс в журнал
 * (contest_vote_annulled) и уведомляет пользователя.
 */
final class VoteAnnulForm extends ConfirmFormBase {

  /**
   * Голос, который аннулируем.
   */
  private ?ContestVote $vote = NULL;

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
    return 'astro_contest_vote_annul_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?ContestVote $contest_vote = NULL): array {
    if (!$contest_vote instanceof ContestVote) {
      throw new NotFoundHttpException('Голос не найден.');
    }
    $this->vote = $contest_vote;
    $form = parent::buildForm($form, $form_state);
    $form['#attributes']['class'][] = 'ast-confirm-form';
    $form['#attributes']['class'][] = 'ast-vote-annul-form';
    $form['#cache']['max-age'] = 0;
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): string {
    return (string) $this->t('Аннулировать голос?');
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): string {
    $vote = $this->vote;
    if ($vote === NULL) {
      return '';
    }
    $voter = $this->manager->loadUser($vote->getUserId());
    $voterName = $voter ? (string) $voter->getDisplayName() : ('Пользователь #' . $vote->getUserId());
    $entry = $this->manager->loadEntry($vote->getEntryId());
    $entryTitle = $entry ? (string) $entry->label() : ('#' . $vote->getEntryId());
    $nomination = $this->manager->termName($vote->getNominationId());
    return (string) $this->t('Голос пользователя «@user» в номинации «@nomination» за работу «@entry» будет удалён. Пользователь получит уведомление, действие попадёт в журнал модерации. Отменить это нельзя.', [
      '@user' => $voterName,
      '@nomination' => $nomination,
      '@entry' => $entryTitle,
    ]);
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): string {
    return (string) $this->t('Аннулировать');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelText(): string {
    return (string) $this->t('Отмена');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    $contestId = $this->vote ? $this->vote->getContestId() : 0;
    return Url::fromRoute('astro_contest.votes', [], $contestId > 0 ? ['query' => ['contest' => $contestId]] : []);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $vote = $this->vote;
    if (!$vote instanceof ContestVote) {
      return;
    }
    $contestId = $vote->getContestId();
    try {
      $this->voteManager->adminAnnulVote($vote);
    }
    catch (\InvalidArgumentException | \RuntimeException $e) {
      $this->messenger()->addError($e->getMessage());
      $form_state->setRebuild(TRUE);
      return;
    }
    catch (\Throwable $e) {
      \Drupal::logger('astro_contest')->error('Не удалось аннулировать голос @id: @message', [
        '@id' => $vote->id(),
        '@message' => $e->getMessage(),
      ]);
      $this->messenger()->addError($this->t('Не удалось аннулировать голос. Попробуйте ещё раз.'));
      $form_state->setRebuild(TRUE);
      return;
    }

    $this->messenger()->addStatus($this->t('Голос аннулирован. Пользователь получил уведомление, запись добавлена в журнал.'));
    $url = Url::fromRoute('astro_contest.votes', [], $contestId > 0 ? ['query' => ['contest' => $contestId]] : [])->toString();
    $response = new RedirectResponse($url, Response::HTTP_SEE_OTHER);
    $response->headers->set('Cache-Control', 'no-store, private');
    $form_state->setResponse($response);
  }

}
