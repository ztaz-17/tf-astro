<?php

declare(strict_types=1);

namespace Drupal\astro_poll\Form;

use Drupal\astro_poll\PollManager;
use Drupal\Component\Utility\Html;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Markup;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Форма голосования в опросе (radio для single, checkbox для multiple).
 *
 * Форма строится внутри страницы опроса (preprocess_node) и отправляется
 * обычным POST на канонический адрес опроса: так голосование работает и на
 * странице опроса, и во встроенном блоке [astro_embed type="poll"], и без JS.
 * После успеха - сообщение и редирект на страницу опроса (303).
 *
 * Для гостя при anonymous_captcha показывается простой арифметический пример:
 * ответ сравнивается с подписанным HMAC токеном, срок жизни токена ограничен.
 * Серверные проверки (даты, повтор, допустимые варианты, настройки) живут в
 * PollManager::castVote(), поэтому прямой POST в обход формы ничего не даст.
 */
final class PollVoteForm extends FormBase {

  /**
   * Префикс ключа группы вариантов в форме (poll_<nid>).
   */
  private const GROUP_PREFIX = 'poll_';

  /**
   * Префикс ключа капчи в форме (captcha_<nid>).
   */
  private const CAPTCHA_PREFIX = 'captcha_';

  /**
   * Конструктор формы.
   */
  public function __construct(
    private readonly PollManager $pollManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('astro_poll.manager'));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'astro_poll_vote_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?NodeInterface $node = NULL): array {
    $node ??= $this->nodeFromState($form_state);
    if (!$node instanceof NodeInterface || !$this->pollManager->isPoll($node)) {
      return $form;
    }

    $nid = (int) $node->id();
    $settings = $this->pollManager->settings();
    $state = $this->pollManager->state($node);
    $options = $this->pollManager->options($node);
    $context = $this->pollManager->voterContext($node);
    $multiple = $this->pollManager->isMultiple($node);

    // Форма имеет смысл только для активного опроса с вариантами и когда
    // голосовать (или менять голос) действительно можно. Все эти проверки
    // повторяются в validate/submit, здесь - чтобы не рисовать лишний HTML.
    if (!$this->pollManager->isAvailable($node) || $options === [] || !$state['is_active']) {
      return $form;
    }
    if (!$context['authenticated'] && !$settings['anonymous_voting']) {
      return $form;
    }
    if ($context['has_voted'] && !$settings['allow_change']) {
      return $form;
    }

    $groupKey = self::GROUP_PREFIX . $nid;
    $plainOptions = [];
    $images = [];
    $selected = [];
    foreach ($options as $option) {
      $key = (string) $option['index'];
      $plainOptions[$key] = $option['text'];
      if ($option['image'] !== NULL) {
        $images[(int) $option['index']] = $option['image'];
      }
      if (in_array($option['index'], $context['selected'], TRUE)) {
        $selected[] = $key;
      }
    }

    $form['#action'] = $node->toUrl('canonical')->toString();
    $form['#attributes']['class'][] = 'ast-poll__form';
    $form['#attributes']['data-astro-poll-form'] = 'true';
    $form['#attributes']['data-poll-nid'] = (string) $nid;
    $form['#attributes']['aria-label'] = (string) $this->t('Голосование в опросе «@title»', ['@title' => $node->label()]);
    $form['#cache']['contexts'] = Cache::mergeContexts($form['#cache']['contexts'] ?? [], ['user', 'session']);
    $form['#cache']['max-age'] = 0;

    $form[$groupKey] = [
      '#type' => 'container',
      '#tree' => TRUE,
      '#attributes' => [
        'class' => ['ast-poll__fieldset'],
        'role' => 'group',
        'aria-labelledby' => 'astro-poll-legend-' . $nid,
      ],
    ];

    $legendText = $multiple
      ? (string) $this->t('Можно выбрать несколько вариантов')
      : (string) $this->t('Выберите один вариант');
    $hintText = $multiple
      ? (string) $this->t('Отметьте все подходящие варианты и нажмите «Проголосовать».')
      : (string) $this->t('Отметьте подходящий вариант и нажмите «Проголосовать».');
    $form[$groupKey]['legend'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => Markup::create(
        Html::escape($legendText) . '<span class="ast-poll__legend-hint">' . Html::escape($hintText) . '</span>'
      ),
      '#attributes' => [
        'id' => 'astro-poll-legend-' . $nid,
        'class' => ['ast-poll__legend'],
      ],
    ];

    $form[$groupKey]['options'] = [
      '#type' => $multiple ? 'checkboxes' : 'radios',
      '#options' => $plainOptions,
      '#default_value' => $multiple ? $selected : ($selected[0] ?? NULL),
      '#process' => [[static::class, 'processOptions']],
      '#images' => $images,
    ];

    if (!$context['authenticated'] && $settings['anonymous_captcha']) {
      $captchaKey = self::CAPTCHA_PREFIX . $nid;
      // На POST форма может собираться заново (кэш форм одношаговых форм не
      // обязателен). Если пользователь уже получил валидный токен, показываем
      // тот же пример: иначе ответ относился бы к другому вопросу.
      $captcha = NULL;
      $userInput = $form_state->getUserInput();
      $submittedToken = $userInput[$captchaKey]['token'] ?? NULL;
      if (is_string($submittedToken) && $submittedToken !== '') {
        $captcha = $this->pollManager->captchaFromToken($nid, $submittedToken);
      }
      $captcha ??= $this->pollManager->buildCaptcha($nid);
      $form[$captchaKey] = [
        '#type' => 'container',
        '#tree' => TRUE,
        '#attributes' => ['class' => ['ast-poll__captcha-wrap']],
      ];
      $form[$captchaKey]['token'] = [
        '#type' => 'hidden',
        '#value' => $captcha['token'],
      ];
      $form[$captchaKey]['answer'] = [
        '#type' => 'textfield',
        '#title' => $captcha['question'],
        '#description' => $captcha['hint'],
        '#placeholder' => (string) $this->t('Ответ'),
        '#required' => TRUE,
        // Своё сообщение вместо английской строки ядра: сайт русскоязычный,
        // переводы ядра могут быть не подгружены.
        '#required_error' => $this->t('Введите ответ на пример.'),
        '#size' => 6,
        '#attributes' => [
          'class' => ['ast-input', 'ast-captcha__input'],
          'inputmode' => 'numeric',
          'autocomplete' => 'off',
          'maxlength' => 4,
        ],
        '#label_attributes' => ['class' => ['ast-captcha__label']],
        '#wrapper_attributes' => ['class' => ['ast-field', 'ast-captcha']],
      ];
    }

    $form['actions'] = [
      '#type' => 'actions',
      '#attributes' => ['class' => ['ast-poll__submit']],
      'submit' => [
        '#type' => 'submit',
        '#value' => $context['has_voted']
          ? $this->t('Изменить голос')
          : $this->t('Проголосовать'),
        '#attributes' => ['class' => ['ast-btn', 'ast-btn--primary']],
      ],
    ];
    if ($context['has_voted'] && $settings['allow_change']) {
      $form['actions']['hint'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('Голос можно изменить: новый выбор заменит предыдущий.'),
        '#attributes' => ['class' => ['ast-poll__hint']],
      ];
    }

    return $form;
  }

  /**
   * Обрабатывает варианты: ядровые radios/checkboxes + картинки и своя тема.
   *
   * Заменяет стандартный #process элементов radios/checkboxes: сначала
   * вызывает ядровой процесс (он создаёт дочерние radio/checkbox и значения),
   * затем навешивает на каждый вариант свою тему astro_poll_option (строка
   * с картинкой и подписью) и обёртку astro_poll_options (список ul).
   *
   * @param array $element
   *   Элемент radios/checkboxes.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   Состояние формы.
   * @param array $complete_form
   *   Форма целиком.
   *
   * @return array
   *   Обработанный элемент.
   */
  public static function processOptions(array &$element, FormStateInterface $form_state, array &$complete_form): array {
    $multiple = ($element['#type'] ?? '') === 'checkboxes';
    $element = $multiple
      ? \Drupal\Core\Render\Element\Checkboxes::processCheckboxes($element, $form_state, $complete_form)
      : \Drupal\Core\Render\Element\Radios::processRadios($element, $form_state, $complete_form);

    $images = is_array($element['#images'] ?? NULL) ? $element['#images'] : [];
    $element['#theme_wrappers'] = ['astro_poll_options'];

    $optionKeys = array_keys($element['#options'] ?? []);
    foreach ($optionKeys as $key) {
      if (!isset($element[$key]) || !is_array($element[$key])) {
        continue;
      }
      $element[$key]['#theme'] = 'astro_poll_option';
      $element[$key]['#theme_wrappers'] = [];
      $element[$key]['#image'] = $images[$key] ?? ($images[(int) $key] ?? NULL);
    }

    // Ядровой FormValidator проверяет присланное значение по #options и при
    // подмене варианта пишет английское «The submitted value ... is not
    // allowed». Проверку допустимых индексов делаем сами в validateForm()
    // (текст из polls.errors.invalid_option), поэтому #options у родителя
    // после создания дочерних элементов убираем. Дочерние radio/checkbox
    // свою валидацию не теряют: значения уже разложены Form API.
    unset($element['#options']);

    return $element;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $node = $this->nodeFromState($form_state);
    if (!$node instanceof NodeInterface || !$this->pollManager->isPoll($node)) {
      $form_state->setErrorByName('', $this->t('Не удалось обработать запрос. Обновите страницу и попробуйте снова.'));
      return;
    }

    $nid = (int) $node->id();
    $settings = $this->pollManager->settings();
    $groupKey = self::GROUP_PREFIX . $nid;
    $optionsKey = $groupKey . '][options';

    $state = $this->pollManager->state($node);
    if ($state['is_not_started']) {
      $form_state->setErrorByName($optionsKey, $this->t('Голосование ещё не началось. Загляните на страницу позже.'));
      return;
    }
    if ($state['is_closed']) {
      $form_state->setErrorByName($optionsKey, $this->t('Голосование уже завершено. Результаты доступны на странице опроса.'));
      return;
    }

    $options = $this->pollManager->options($node);
    $multiple = $this->pollManager->isMultiple($node);
    $raw = $form_state->getValue([$groupKey, 'options']);
    $selected = $this->normalizeSelection($raw, $options, $multiple);

    if ($selected === NULL) {
      $form_state->setErrorByName($optionsKey, $this->t('Такого варианта в опросе нет. Обновите страницу и попробуйте снова.'));
    }
    elseif ($selected === []) {
      $form_state->setErrorByName(
        $optionsKey,
        $multiple
          ? $this->t('Выберите хотя бы один вариант ответа.')
          : $this->t('Выберите один вариант ответа.')
      );
    }
    elseif (!$multiple && count($selected) !== 1) {
      $form_state->setErrorByName($optionsKey, $this->t('В этом опросе можно выбрать только один вариант. Снимите лишние отметки.'));
    }

    $context = $this->pollManager->voterContext($node);
    if (!$context['authenticated'] && !$settings['anonymous_voting']) {
      $form_state->setErrorByName($optionsKey, $this->t('Голосовать могут только зарегистрированные читатели. Войдите в аккаунт или создайте новый.'));
      return;
    }
    if ($context['has_voted'] && !$settings['allow_change']) {
      $form_state->setErrorByName($optionsKey, $this->t('Вы уже голосовали в этом опросе. Повторный голос не засчитан.'));
      return;
    }

    if (!$context['authenticated'] && $settings['anonymous_captcha']) {
      $captchaKey = self::CAPTCHA_PREFIX . $nid;
      $captcha = $form_state->getValue($captchaKey);
      $token = is_array($captcha) ? (string) ($captcha['token'] ?? '') : '';
      $answer = is_array($captcha) ? (string) ($captcha['answer'] ?? '') : '';
      $result = $this->pollManager->validateCaptcha($nid, $token, $answer);
      if ($result !== 'ok') {
        $message = match ($result) {
          'empty' => $this->t('Введите ответ на пример.'),
          'expired' => $this->t('Проверочный пример устарел. Обновите страницу и попробуйте снова.'),
          default => $this->t('Неверный ответ. Решите пример ещё раз.'),
        };
        $form_state->setErrorByName($captchaKey . '][answer', $message);
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $node = $this->nodeFromState($form_state);
    if (!$node instanceof NodeInterface || !$this->pollManager->isPoll($node)) {
      return;
    }

    $nid = (int) $node->id();
    $groupKey = self::GROUP_PREFIX . $nid;
    $raw = $form_state->getValue([$groupKey, 'options']);
    $selected = $this->normalizeSelection(
      $raw,
      $this->pollManager->options($node),
      $this->pollManager->isMultiple($node)
    );
    if ($selected === NULL || $selected === []) {
      $form_state->setRebuild(TRUE);
      return;
    }

    try {
      $result = $this->pollManager->castVote($node, $selected);
    }
    catch (\RuntimeException $e) {
      $this->messenger()->addError($e->getMessage());
      $form_state->setRebuild(TRUE);
      return;
    }
    catch (\Throwable $e) {
      \Drupal::logger('astro_poll')->error('Опрос @nid: не удалось сохранить голос: @message', [
        '@nid' => $nid,
        '@message' => $e->getMessage(),
      ]);
      $this->messenger()->addError($this->t('Не удалось сохранить голос. Попробуйте ещё раз.'));
      $form_state->setRebuild(TRUE);
      return;
    }

    $this->messenger()->addStatus(
      $result['replaced']
        ? $this->t('Ваш голос изменён.')
        : $this->t('Спасибо, ваш голос учтён.')
    );

    $url = $node->toUrl('canonical', ['absolute' => TRUE])->toString();
    $response = new RedirectResponse($url, Response::HTTP_SEE_OTHER);
    $response->headers->set('Cache-Control', 'no-store, private');
    if ($result['set_cookie'] && $result['token'] !== '') {
      $response->headers->setCookie($this->pollManager->cookie($nid, $result['token']));
    }
    $form_state->setResponse($response);
  }

  /**
   * Приводит отправленный выбор к списку допустимых индексов.
   *
   * @param mixed $raw
   *   Значение элемента options (строка для radios, массив для checkboxes).
   * @param array<int, array{index: int}> $options
   *   Варианты опроса.
   * @param bool $multiple
   *   Multi-опрос.
   *
   * @return array<int, int>|null
   *   Индексы или NULL, если среди выбранных есть недопустимый вариант.
   */
  private function normalizeSelection(mixed $raw, array $options, bool $multiple): ?array {
    $allowed = array_map(static fn (array $option): int => (int) $option['index'], $options);
    $values = [];
    if (is_array($raw)) {
      // Form API кладёт в массив чекбоксов выбранные ключи строками, а снятые -
      // NULL или целый 0 (маркер неотмеченного чекбокса). Вариант с индексом 0
      // приходит строкой '0', поэтому целый 0 отбрасываем только здесь.
      foreach ($raw as $value) {
        if ($value === NULL || $value === '' || $value === 0) {
          continue;
        }
        $values[] = $value;
      }
    }
    elseif ($raw !== NULL && $raw !== '') {
      $values[] = $raw;
    }

    $selected = [];
    foreach ($values as $value) {
      if (!is_int($value) && !(is_string($value) && preg_match('/^\d+$/', $value) === 1)) {
        return NULL;
      }
      $index = (int) $value;
      if (!in_array($index, $allowed, TRUE)) {
        return NULL;
      }
      $selected[$index] = TRUE;
    }

    $selected = array_keys($selected);
    sort($selected);

    if ($multiple) {
      return $selected;
    }
    return $selected;
  }

  /**
   * Достаёт узел опроса из состояния формы.
   */
  private function nodeFromState(FormStateInterface $form_state): ?NodeInterface {
    $args = $form_state->getBuildInfo()['args'] ?? [];
    $node = $args[0] ?? NULL;
    if ($node instanceof NodeInterface) {
      return $node;
    }
    return NULL;
  }

}
