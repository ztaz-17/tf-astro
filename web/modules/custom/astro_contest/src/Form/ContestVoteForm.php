<?php

declare(strict_types=1);

namespace Drupal\astro_contest\Form;

use Drupal\Component\Utility\Html;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Url;
use Drupal\astro_contest\Service\ContestManager;
use Drupal\astro_contest\Service\ContestVoteManager;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Форма голосования за работу конкурса.
 *
 * Один класс для двух мест:
 * - страница конкурса: radio по всем опубликованным работам номинации;
 * - страница работы: скрытое поле с работой и кнопка «Голосовать за работу».
 *
 * Форма отправляется обычным POST на текущую страницу, после успеха -
 * редирект с якорем. Все проверки (период, право, возраст аккаунта, повтор,
 * смена голоса, лимит смен) живут в ContestVoteManager::castVote().
 */
final class ContestVoteForm extends DynamicFormBase {

  /**
   * Конструктор формы.
   */
  public function __construct(
    private readonly ContestManager $manager,
    private readonly ContestVoteManager $voteManager,
    private readonly AccountProxyInterface $accountProxy,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('astro_contest.manager'),
      $container->get('astro_contest.vote_manager'),
      $container->get('current_user'),
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function defaultFormId(): string {
    return 'astro_contest_vote_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?NodeInterface $contest = NULL, int $nominationId = 0, ?int $entryId = NULL, array $ui = []): array {
    if (!$contest instanceof NodeInterface || !$this->manager->isContest($contest) || $nominationId <= 0) {
      return [];
    }

    $context = $this->voteManager->votingContext($contest, $this->accountProxy);
    if (!$context['allowed']) {
      return [];
    }

    $entries = $this->candidateEntries($contest, $nominationId, $entryId);
    if ($entries === []) {
      return [];
    }

    $uid = (int) $this->accountProxy->id();
    $existingVotes = $this->voteManager->userVotes($contest, $uid);
    $existing = $existingVotes[$nominationId] ?? NULL;
    $alreadyVoted = $existing !== NULL;
    $allowChange = $contest->hasField('field_vote_change') && (bool) $contest->get('field_vote_change')->value;

    // На странице работы, если голос уже отдан за неё, форма не нужна.
    if ($entryId !== NULL && $existing !== NULL && $existing->getEntryId() === $entryId) {
      return [];
    }
    // На странице конкурса при запрете смены и уже отданном голосе форма не нужна.
    if ($entryId === NULL && $alreadyVoted && !$allowChange) {
      return [];
    }

    $options = [];
    $default = NULL;
    $currentEntryId = $existing ? $existing->getEntryId() : 0;
    foreach ($entries as $entry) {
      $eid = (int) $entry->id();
      $title = (string) $entry->label();
      $author = $this->manager->entryAuthor($entry);
      $authorName = $author ? (string) $author->getDisplayName() : '';
      $ageId = (int) ($entry->get('field_age_category')->target_id ?? 0);
      $ageName = $this->manager->termName($ageId);
      $metaParts = array_filter([$authorName, $ageName], static fn (string $part): bool => $part !== '');
      $meta = implode(', ', $metaParts);
      $options[(string) $eid] = Markup::create(
        '<span class="ast-vote-option__title">' . Html::escape($title) . '</span>'
        . ($meta !== '' ? '<span class="ast-vote-option__meta">' . Html::escape($meta) . '</span>' : '')
      );
      if ($currentEntryId === $eid) {
        $default = (string) $eid;
      }
    }

    if ($entryId !== NULL && !isset($options[(string) $entryId])) {
      return [];
    }

    $form['#action'] = $this->actionUrl($contest, $nominationId, $entryId);
    $form['#attributes']['data-astro-vote-form'] = 'true';
    $form['#attributes']['data-nomination'] = (string) $nominationId;
    $form['#attributes']['aria-label'] = $entryId !== NULL
      ? (string) $this->t('Голосование за работу')
      : (string) $this->t('Голосование в номинации');
    $form['#cache']['contexts'] = Cache::mergeContexts($form['#cache']['contexts'] ?? [], ['user', 'session']);
    $form['#cache']['max-age'] = 0;

    $buttonValue = $alreadyVoted ? 'Изменить голос' : 'Голосовать';

    if ($entryId !== NULL) {
      // Страница работы: форма - только скрытое поле и кнопка; карточку и
      // заголовок рисует node--contest-entry.html.twig.
      $form['#attributes']['class'][] = 'ast-contest-vote__actions';
      $form['entry'] = [
        '#type' => 'hidden',
        '#value' => (string) $entryId,
      ];
      $form['actions'] = [
        '#type' => 'actions',
        '#attributes' => ['class' => ['ast-contest-vote__actions']],
      ];
      $form['actions']['submit'] = [
        '#type' => 'submit',
        '#value' => $buttonValue,
        '#button_type' => 'primary',
        '#attributes' => ['class' => ['ast-btn', 'ast-btn--primary']],
      ];
      return $form;
    }

    // Страница конкурса: форма-карточка с заголовком, подсказкой, радио,
    // статусом и кнопкой. Обёртка .ast-card__body - контейнер без #tree,
    // поэтому значения остаются на верхнем уровне формы.
    $form['#attributes']['class'][] = 'ast-contest-vote';
    $form['#attributes']['class'][] = 'ast-card';
    $form['body'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['ast-card__body']],
    ];
    $body = &$form['body'];
    $body['title'] = [
      '#type' => 'html_tag',
      '#tag' => 'h3',
      '#value' => (string) ($ui['title'] ?? 'Голосование'),
      '#attributes' => ['class' => ['ast-contest-vote__title']],
    ];
    if (!empty($ui['hint'])) {
      $body['hint'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => (string) $ui['hint'],
        '#attributes' => ['class' => ['ast-contest-vote__hint']],
      ];
    }
    $body['entry'] = [
      '#type' => 'radios',
      '#options' => $options,
      '#default_value' => $default,
      '#required' => TRUE,
      '#required_error' => 'Выберите работу, за которую хотите проголосовать.',
      '#attributes' => ['class' => ['ast-vote-options']],
      '#wrapper_attributes' => ['class' => ['ast-field', 'ast-vote-field']],
    ];
    if (!empty($ui['status']) && is_array($ui['status'])) {
      $body['status'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => (string) ($ui['status']['text'] ?? ''),
        '#attributes' => ['class' => ['ast-contest-vote__status', 'ast-contest-vote__status--' . ($ui['status']['type'] ?? 'info')]],
      ];
    }
    $body['actions'] = [
      '#type' => 'actions',
      '#attributes' => ['class' => ['ast-contest-vote__actions']],
    ];
    $body['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $buttonValue,
      '#button_type' => 'primary',
      '#attributes' => ['class' => ['ast-btn', 'ast-btn--primary']],
    ];
    unset($body);

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $args = $form_state->getBuildInfo()['args'] ?? [];
    $contest = $args[0] ?? NULL;
    $nominationId = (int) ($args[1] ?? 0);
    $entryId = isset($args[2]) ? (int) $args[2] : NULL;
    if (!$contest instanceof NodeInterface || !$this->manager->isContest($contest)) {
      $form_state->setErrorByName('', $this->t('Не удалось обработать запрос. Обновите страницу и попробуйте снова.'));
      return;
    }

    $selected = $form_state->getValue('entry');
    if ($selected === NULL || $selected === '' || !is_numeric($selected)) {
      $form_state->setErrorByName('entry', $this->t('Выберите работу, за которую хотите проголосовать.'));
      return;
    }
    $selectedId = (int) $selected;
    if ($entryId !== NULL && $selectedId !== $entryId) {
      $form_state->setErrorByName('entry', $this->t('Не удалось определить работу. Обновите страницу и попробуйте снова.'));
      return;
    }

    try {
      $result = $this->voteManager->castVote($contest, $nominationId, $selectedId, $this->accountProxy);
      $form_state->set('astro_vote_result', $result);
      $form_state->set('astro_vote_contest', $contest);
      $form_state->set('astro_vote_entry_id', $selectedId);
    }
    catch (\RuntimeException $e) {
      $form_state->setErrorByName('entry', $e->getMessage());
    }
    catch (\Throwable $e) {
      \Drupal::logger('astro_contest')->error('Конкурс @cid: не удалось сохранить голос: @message', [
        '@cid' => $contest->id(),
        '@message' => $e->getMessage(),
      ]);
      $form_state->setErrorByName('entry', $this->t('Не удалось сохранить голос. Попробуйте ещё раз.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $result = $form_state->get('astro_vote_result');
    $contest = $form_state->get('astro_vote_contest');
    if (!is_array($result) || !$contest instanceof NodeInterface) {
      return;
    }

    if (!empty($result['already'])) {
      $this->messenger()->addStatus($this->t('Ваш голос уже отдан за эту работу.'));
    }
    elseif (!empty($result['replaced'])) {
      $this->messenger()->addStatus($this->t('Ваш голос изменён.'));
    }
    else {
      $this->messenger()->addStatus($this->t('Спасибо, ваш голос учтён.'));
    }

    $args = $form_state->getBuildInfo()['args'] ?? [];
    $entryId = isset($args[2]) ? (int) $args[2] : NULL;
    $nominationId = (int) ($args[1] ?? 0);
    $url = $this->redirectUrl($contest, $nominationId, $entryId);
    $response = new RedirectResponse($url, Response::HTTP_SEE_OTHER);
    $response->headers->set('Cache-Control', 'no-store, private');
    $form_state->setResponse($response);
  }

  /**
   * Работы-кандидаты для формы.
   *
   * @return array<int, \Drupal\node\NodeInterface>
   *   Опубликованные работы.
   */
  private function candidateEntries(NodeInterface $contest, int $nominationId, ?int $entryId): array {
    if ($entryId !== NULL) {
      $candidate = $this->entityStorage()->load($entryId);
      if (!$candidate instanceof NodeInterface
        || $this->manager->entryStatus($candidate) !== 'published'
        || !$candidate->isPublished()
        || (int) ($candidate->get('field_contest')->target_id ?? 0) !== (int) $contest->id()
        || (int) ($candidate->get('field_nomination')->target_id ?? 0) !== $nominationId) {
        return [];
      }
      return [$candidate];
    }
    return $this->manager->publishedEntries($contest, ['nomination' => $nominationId]);
  }

  /**
   * Хранилище узлов.
   */
  private function entityStorage(): \Drupal\Core\Entity\EntityStorageInterface {
    return \Drupal::entityTypeManager()->getStorage('node');
  }

  /**
   * URL действия формы: текущая страница конкурса или работы.
   */
  private function actionUrl(NodeInterface $contest, int $nominationId, ?int $entryId): string {
    $query = [];
    foreach (['nomination', 'age'] as $key) {
      $value = \Drupal::request()->query->get($key);
      if (is_scalar($value) && preg_match('/^\d+$/', (string) $value) === 1) {
        $query[$key] = (int) $value;
      }
    }
    if ($entryId !== NULL) {
      $entry = $this->entityStorage()->load($entryId);
      if ($entry instanceof NodeInterface) {
        return $this->manager->entryUrl($entry);
      }
    }
    return $this->manager->contestUrl($contest, $query);
  }

  /**
   * URL редиректа после голосования: с якорем на форму/номинацию.
   */
  private function redirectUrl(NodeInterface $contest, int $nominationId, ?int $entryId): string {
    $query = [];
    foreach (['nomination', 'age'] as $key) {
      $value = \Drupal::request()->query->get($key);
      if (is_scalar($value) && preg_match('/^\d+$/', (string) $value) === 1) {
        $query[$key] = (int) $value;
      }
    }
    if ($entryId !== NULL) {
      $entry = $this->entityStorage()->load($entryId);
      if ($entry instanceof NodeInterface) {
        return $this->manager->entryUrl($entry, ['fragment' => 'vote']);
      }
    }
    return $this->manager->contestUrl($contest, $query, 'nomination-' . $nominationId);
  }

}
