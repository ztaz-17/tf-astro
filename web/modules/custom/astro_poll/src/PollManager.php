<?php

declare(strict_types=1);

namespace Drupal\astro_poll;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\astro_poll\Entity\PollVote;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Механика опросов: состояние, варианты, голоса, результаты, капча, cookie.
 *
 * Сервис не рендерит страницы и не знает про Form API: он отдаёт данные,
 * проверяет право голоса и сохраняет строки poll_vote. Форма голосования
 * (PollVoteForm), экспорт (PollExportController) и preprocess_node только
 * вызывают его методы.
 *
 * Ключевые правила:
 * - один голос на опрос для авторизованного (uid);
 * - для гостя - по токену cookie astro_poll_<nid>, а если cookie нет и
 *   включён anonymous_by_ip - по хешу IP;
 * - при allow_change старые строки этого голосующего заменяются новыми;
 * - процент считается от числа уникальных голосующих (total_voters), поэтому
 *   в multi-опросе сумма процентов может быть больше 100.
 */
final class PollManager {

  use StringTranslationTrait;

  /**
   * Имя конфигурации настроек.
   */
  public const SETTINGS_NAME = 'astro_poll.settings';

  /**
   * Префикс cookie голосующего: astro_poll_<nid>.
   */
  public const COOKIE_PREFIX = 'astro_poll_';

  /**
   * Значения настроек по умолчанию.
   */
  private const DEFAULTS = [
    'allow_change' => FALSE,
    'anonymous_voting' => TRUE,
    'anonymous_captcha' => TRUE,
    'anonymous_by_ip' => TRUE,
  ];

  /**
   * Формат токена в cookie: 32 hex-символа (16 случайных байт).
   */
  private const TOKEN_PATTERN = '/^[a-f0-9]{32}$/';

  /**
   * Время жизни проверочного примера, секунд.
   */
  private const CAPTCHA_TTL = 7200;

  /**
   * Время жизни cookie голосующего, секунд (год).
   */
  private const COOKIE_LIFETIME = 31536000;

  /**
   * Названия месяцев в родительном падеже (для вывода дат по-русски).
   */
  private const MONTHS = [
    1 => 'января',
    2 => 'февраля',
    3 => 'марта',
    4 => 'апреля',
    5 => 'мая',
    6 => 'июня',
    7 => 'июля',
    8 => 'августа',
    9 => 'сентября',
    10 => 'октября',
    11 => 'ноября',
    12 => 'декабря',
  ];

  /**
   * Конструктор сервиса.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly FileUrlGeneratorInterface $fileUrlGenerator,
    private readonly TimeInterface $time,
    private readonly RequestStack $requestStack,
    private readonly AccountProxyInterface $currentUser,
    private readonly Connection $database,
    private readonly LoggerChannelInterface $logger,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('config.factory'),
      $container->get('file_url_generator'),
      $container->get('datetime.time'),
      $container->get('request_stack'),
      $container->get('current_user'),
      $container->get('database'),
      $container->get('logger.channel.astro_poll'),
    );
  }

  /**
   * Настройки модуля с учётом значений по умолчанию.
   *
   * @return array{allow_change: bool, anonymous_voting: bool, anonymous_captcha: bool, anonymous_by_ip: bool}
   *   Настройки.
   */
  public function settings(): array {
    $config = $this->configFactory->get(self::SETTINGS_NAME);
    $settings = self::DEFAULTS;
    foreach (self::DEFAULTS as $key => $default) {
      $value = $config->get($key);
      if ($value !== NULL) {
        $settings[$key] = (bool) $value;
      }
    }
    return $settings;
  }

  /**
   * Является ли узел опросом.
   */
  public function isPoll(NodeInterface $node): bool {
    return $node->bundle() === 'poll';
  }

  /**
   * Доступен ли опрос для показа и голосования.
   */
  public function isAvailable(NodeInterface $node): bool {
    return $this->isPoll($node) && $node->isPublished();
  }

  /**
   * Тип ответа: true для multi-опроса.
   */
  public function isMultiple(NodeInterface $node): bool {
    if (!$node->hasField('field_poll_type')) {
      return FALSE;
    }
    return ($node->get('field_poll_type')->value ?? 'single') === 'multiple';
  }

  /**
   * Варианты ответа с изображениями.
   *
   * Текст берётся из field_poll_options (дельта = индекс варианта), картинка -
   * из field_poll_option_images с тем же дельто-индексом. Пустые варианты
   * пропускаются, но индекс остаётся исходной дельтой: так голос, картинка и
   * результат не разъезжаются, даже если в середине списка осталась пустая
   * строка.
   *
   * @return array<int, array{index: int, text: string, image: array{url: string, alt: string}|null}>
   *   Список вариантов.
   */
  public function options(NodeInterface $node): array {
    if (!$node->hasField('field_poll_options')) {
      return [];
    }

    $images = [];
    if ($node->hasField('field_poll_option_images') && !$node->get('field_poll_option_images')->isEmpty()) {
      foreach ($node->get('field_poll_option_images') as $delta => $item) {
        $file = $item->entity ?? NULL;
        if ($file === NULL || !method_exists($file, 'getFileUri')) {
          continue;
        }
        try {
          $url = (string) $this->fileUrlGenerator->generateString($file->getFileUri());
        }
        catch (\Throwable $e) {
          $this->logger->warning('Опрос @nid: не удалось получить URL картинки варианта @delta: @message', [
            '@nid' => $node->id(),
            '@delta' => $delta,
            '@message' => $e->getMessage(),
          ]);
          continue;
        }
        if ($url === '') {
          continue;
        }
        $images[(int) $delta] = [
          'url' => $url,
          'alt' => trim((string) ($item->alt ?? '')),
        ];
      }
    }

    $options = [];
    foreach ($node->get('field_poll_options') as $delta => $item) {
      $text = trim((string) ($item->value ?? ''));
      if ($text === '') {
        continue;
      }
      $image = $images[(int) $delta] ?? NULL;
      if ($image !== NULL && $image['alt'] === '') {
        $image['alt'] = $text;
      }
      $options[] = [
        'index' => (int) $delta,
        'text' => $text,
        'image' => $image,
      ];
    }

    return $options;
  }

  /**
   * Текст вопроса без HTML (для экспорта и служебных нужд).
   */
  public function questionText(NodeInterface $node): string {
    $raw = '';
    if ($node->hasField('field_poll_question')) {
      $raw = (string) ($node->get('field_poll_question')->value ?? '');
    }
    $text = html_entity_decode(strip_tags($raw), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    if ($text === '') {
      $text = trim((string) $node->label());
    }
    return $text !== '' ? $text : (string) $this->t('Опрос');
  }

  /**
   * Состояние опроса по датам начала и окончания.
   *
   * Поля field_poll_start / field_poll_end имеют тип datetime с датой (без
   * времени) и хранят значение в UTC-ориентированном виде. Для даты без
   * времени начало трактуется как 00:00:00 Europe/Moscow, окончание - как
   * 23:59:59 Europe/Moscow; если в поле есть время, оно считается UTC.
   * Пустая дата - без ограничения.
   *
   * @return array<string, mixed>
   *   status (not_started|active|closed), подписи, флаги, даты.
   */
  public function state(NodeInterface $node): array {
    $now = (int) $this->time->getRequestTime();
    $start = $this->dateBoundary($node, 'field_poll_start', FALSE);
    $end = $this->dateBoundary($node, 'field_poll_end', TRUE);

    $status = 'active';
    if ($start !== NULL && $now < $start['ts']) {
      $status = 'not_started';
    }
    elseif ($end !== NULL && $now > $end['ts']) {
      $status = 'closed';
    }

    $labels = [
      'not_started' => (string) $this->t('Голосование ещё не началось'),
      'active' => (string) $this->t('Идёт голосование'),
      'closed' => (string) $this->t('Голосование завершено'),
    ];
    $badges = [
      'not_started' => (string) $this->t('Скоро старт'),
      'active' => (string) $this->t('Идёт голосование'),
      'closed' => (string) $this->t('Завершён'),
    ];

    return [
      'status' => $status,
      'status_label' => $labels[$status],
      'badge_label' => $badges[$status],
      'is_not_started' => $status === 'not_started',
      'is_active' => $status === 'active',
      'is_closed' => $status === 'closed',
      'start' => $start,
      'end' => $end,
      'now' => $now,
    ];
  }

  /**
   * Контекст текущего голосующего: кто он, голосовал ли и какие варианты выбрал.
   *
   * @param \Drupal\node\NodeInterface $node
   *   Опрос.
   * @param \Symfony\Component\HttpFoundation\Request|null $request
   *   Запрос (по умолчанию текущий).
   * @param array<int, \Drupal\astro_poll\Entity\PollVote>|null $votes
   *   Заранее загруженные голоса опроса (необязательно).
   *
   * @return array<string, mixed>
   *   uid, authenticated, token, ip_hash, voter_key, identity, existing_ids,
   *   selected, has_voted, matched_by.
   */
  public function voterContext(NodeInterface $node, ?Request $request = NULL, ?array $votes = NULL): array {
    $request ??= $this->currentRequest();
    $nid = (int) $node->id();
    $uid = (int) $this->currentUser->id();
    $settings = $this->settings();
    $token = $this->cookieToken($request, $nid);
    $ipHash = $this->ipHash($request);
    $votes ??= $this->loadVotes($node);

    $existing = [];
    $matchedBy = 'none';
    foreach ($votes as $vote) {
      $rowUid = $vote->getUserId();
      $rowKey = $vote->getVoterKey();
      $rowIp = $vote->getIpHash();
      $match = FALSE;

      if ($uid > 0) {
        if ($rowUid === $uid) {
          $match = TRUE;
          $matchedBy = 'uid';
        }
        elseif ($rowUid === 0 && $token !== '' && $rowKey === $token) {
          // Гость проголосовал в этом браузере, потом вошёл в аккаунт:
          // считаем голос уже отданным, чтобы не было двойного учёта.
          $match = TRUE;
          $matchedBy = 'cookie';
        }
      }
      elseif ($rowUid === 0) {
        if ($token !== '') {
          if ($rowKey === $token) {
            $match = TRUE;
            $matchedBy = 'cookie';
          }
        }
        elseif ($settings['anonymous_by_ip'] && $ipHash !== '' && $rowIp === $ipHash) {
          $match = TRUE;
          $matchedBy = 'ip';
        }
      }

      if ($match) {
        $existing[] = $vote;
      }
    }

    $existingIds = array_map(static fn (PollVote $vote): int => (int) $vote->id(), $existing);
    $selected = array_values(array_unique(array_map(static fn (PollVote $vote): int => $vote->getOptionIndex(), $existing)));
    sort($selected);

    $voterKey = $uid > 0 ? 'uid:' . $uid : $token;

    return [
      'uid' => $uid,
      'authenticated' => $uid > 0,
      'token' => $token,
      'ip_hash' => $ipHash,
      'voter_key' => $voterKey,
      'identity' => $this->voterIdentity($uid, $voterKey, $ipHash),
      'existing_ids' => $existingIds,
      'selected' => $selected,
      'has_voted' => $existing !== [],
      'matched_by' => $matchedBy,
    ];
  }

  /**
   * Результаты опроса: абсолютные числа, проценты и отметка выбора пользователя.
   *
   * @return array<string, mixed>
   *   options (index, text, image, count, count_label, percent, percent_label,
   *   is_selected), total_voters, total_votes, voters_word, max_count,
   *   has_votes, has_options, is_multiple, selected, has_voted, voter.
   */
  public function results(NodeInterface $node, ?Request $request = NULL): array {
    $request ??= $this->currentRequest();
    $votes = $this->loadVotes($node);
    [$counts, $voters, $totalVotes] = $this->collectVotes($votes);
    $context = $this->voterContext($node, $request, $votes);
    $totalVoters = count($voters);
    $selected = $context['selected'];

    $rows = [];
    $maxCount = 0;
    foreach ($this->options($node) as $option) {
      $count = $counts[$option['index']] ?? 0;
      // На странице проценты целые (как в макете), в экспорте - с одним
      // знаком после запятой.
      $percent = $totalVoters > 0 ? (int) round($count / $totalVoters * 100) : 0;
      $maxCount = max($maxCount, $count);
      $rows[] = [
        'index' => $option['index'],
        'text' => $option['text'],
        'image' => $option['image'],
        'count' => $count,
        'count_label' => $count . ' ' . $this->pluralize($count, 'голос', 'голоса', 'голосов'),
        'percent' => $percent,
        'percent_label' => (string) $percent,
        'is_selected' => in_array($option['index'], $selected, TRUE),
      ];
    }

    return [
      'options' => $rows,
      'total_voters' => $totalVoters,
      'total_votes' => $totalVotes,
      'voters_word' => $this->pluralize($totalVoters, 'участник', 'участника', 'участников'),
      'max_count' => $maxCount,
      'has_votes' => $totalVoters > 0,
      'has_options' => $rows !== [],
      'is_multiple' => $this->isMultiple($node),
      'selected' => $selected,
      'has_voted' => $context['has_voted'],
      'voter' => $context,
    ];
  }

  /**
   * Данные для выгрузки: вопрос и строки «вариант, голоса, процент».
   *
   * @return array{question: string, rows: array<int, array{option: string, votes: int, percent: string}>, total_voters: int, total_votes: int}
   *   Данные экспорта.
   */
  public function exportData(NodeInterface $node): array {
    $votes = $this->loadVotes($node);
    [$counts, $voters, $totalVotes] = $this->collectVotes($votes);
    $totalVoters = count($voters);

    $rows = [];
    foreach ($this->options($node) as $option) {
      $count = $counts[$option['index']] ?? 0;
      $percent = $totalVoters > 0 ? round($count / $totalVoters * 100, 1) : 0.0;
      $rows[] = [
        'option' => $option['text'],
        'votes' => $count,
        // В экспорте процент всегда с одним знаком после запятой: 12,5%.
        'percent' => number_format($percent, 1, ',', '') . '%',
      ];
    }

    return [
      'question' => $this->questionText($node),
      'rows' => $rows,
      'total_voters' => $totalVoters,
      'total_votes' => $totalVotes,
    ];
  }

  /**
   * Сохраняет голос: проверяет правила, при allow_change заменяет старый.
   *
   * @param \Drupal\node\NodeInterface $node
   *   Опрос.
   * @param array<int, int|string> $optionIndexes
   *   Выбранные индексы вариантов.
   * @param \Symfony\Component\HttpFoundation\Request|null $request
   *   Запрос (по умолчанию текущий).
   *
   * @return array{token: string, set_cookie: bool, replaced: bool, selected: array<int, int>}
   *   Токен для cookie (только для гостя), нужно ли ставить cookie, был ли
   *   заменён прежний голос, итоговые индексы.
   *
   * @throws \RuntimeException
   *   Если голосовать нельзя (даты, настройки, повтор, недопустимый вариант).
   */
  public function castVote(NodeInterface $node, array $optionIndexes, ?Request $request = NULL): array {
    $request ??= $this->currentRequest();
    $settings = $this->settings();

    if (!$this->isAvailable($node)) {
      throw new \RuntimeException((string) $this->t('Опрос не найден или снят с публикации.'));
    }

    $state = $this->state($node);
    if ($state['is_not_started']) {
      throw new \RuntimeException((string) $this->t('Голосование ещё не началось. Загляните на страницу позже.'));
    }
    if ($state['is_closed']) {
      throw new \RuntimeException((string) $this->t('Голосование уже завершено. Результаты доступны на странице опроса.'));
    }

    $options = $this->options($node);
    if ($options === []) {
      throw new \RuntimeException((string) $this->t('В опросе пока нет вариантов ответа.'));
    }

    $allowed = array_map(static fn (array $option): int => $option['index'], $options);
    $selected = [];
    $invalid = FALSE;
    foreach ($optionIndexes as $value) {
      if (!is_int($value) && !(is_string($value) && preg_match('/^\d+$/', $value) === 1)) {
        $invalid = TRUE;
        continue;
      }
      $index = (int) $value;
      if (!in_array($index, $allowed, TRUE)) {
        $invalid = TRUE;
        continue;
      }
      $selected[$index] = TRUE;
    }
    $selected = array_keys($selected);
    sort($selected);

    if ($invalid) {
      throw new \RuntimeException((string) $this->t('Такого варианта в опросе нет. Обновите страницу и попробуйте снова.'));
    }
    if ($selected === []) {
      throw new \RuntimeException((string) $this->t('Выберите хотя бы один вариант ответа.'));
    }
    if (!$this->isMultiple($node) && count($selected) !== 1) {
      throw new \RuntimeException((string) $this->t('В этом опросе можно выбрать только один вариант. Снимите лишние отметки.'));
    }

    $context = $this->voterContext($node, $request);
    if (!$context['authenticated'] && !$settings['anonymous_voting']) {
      throw new \RuntimeException((string) $this->t('Голосовать могут только зарегистрированные читатели. Войдите в аккаунт или создайте новый.'));
    }
    if ($context['has_voted'] && !$settings['allow_change']) {
      throw new \RuntimeException((string) $this->t('Вы уже голосовали в этом опросе. Повторный голос не засчитан.'));
    }

    $uid = (int) $context['uid'];
    $token = (string) $context['token'];
    $setCookie = FALSE;
    if ($uid === 0) {
      if ($token === '') {
        $token = $this->generateToken();
        $setCookie = TRUE;
      }
      $voterKey = $token;
    }
    else {
      $voterKey = 'uid:' . $uid;
    }

    /** @var \Drupal\Core\Entity\EntityStorageInterface $storage */
    $storage = $this->entityTypeManager->getStorage('poll_vote');
    $transaction = $this->database->startTransaction();
    try {
      // Перепроверяем внутри транзакции: пока форма валидировалась, голос
      // мог успеть уйти из другой вкладки.
      $fresh = $this->voterContext($node, $request);
      if ($fresh['has_voted'] && !$settings['allow_change']) {
        throw new \RuntimeException((string) $this->t('Вы уже голосовали в этом опросе. Повторный голос не засчитан.'));
      }
      if ($fresh['existing_ids'] !== []) {
        $old = $storage->loadMultiple($fresh['existing_ids']);
        if ($old !== []) {
          $storage->delete($old);
        }
      }

      $created = (int) $this->time->getRequestTime();
      foreach ($selected as $index) {
        $storage->save($storage->create([
          'poll' => ['target_id' => (int) $node->id()],
          'uid' => ['target_id' => $uid],
          'option_index' => $index,
          'voter_key' => $voterKey,
          'ip_hash' => (string) $context['ip_hash'],
          'created' => $created,
        ]));
      }
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }

    return [
      'token' => $uid === 0 ? $token : '',
      'set_cookie' => $setCookie,
      'replaced' => $context['has_voted'],
      'selected' => $selected,
    ];
  }

  /**
   * Имя cookie для опроса.
   */
  public function cookieName(int $nid): string {
    return self::COOKIE_PREFIX . $nid;
  }

  /**
   * Cookie голосующего: случайный токен, Path=/, HttpOnly, SameSite=Lax.
   *
   * Флаг Secure по умолчанию включён (сайт работает по HTTPS). Для локального
   * HTTP-стенда его можно выключить настройкой $settings['astro_poll_secure_cookie'].
   */
  public function cookie(int $nid, string $token): Cookie {
    return Cookie::create(
      $this->cookieName($nid),
      $token,
      (int) $this->time->getRequestTime() + self::COOKIE_LIFETIME,
      '/',
      NULL,
      (bool) Settings::get('astro_poll_secure_cookie', TRUE),
      TRUE,
      FALSE,
      Cookie::SAMESITE_LAX,
    );
  }

  /**
   * Собирает проверочный пример и HMAC-подписанный токен.
   *
   * @return array{token: string, question: \Drupal\Core\Render\Markup, hint: string}
   *   Токен, текст примера и подсказка.
   */
  public function buildCaptcha(int $nid): array {
    $a = random_int(2, 9);
    $b = random_int(1, 9);
    $expires = (int) $this->time->getRequestTime() + self::CAPTCHA_TTL;
    $payload = $nid . '|' . $a . '|' . $b . '|' . $expires;
    $token = $this->base64UrlEncode($payload) . '.' . $this->base64UrlEncode($this->captchaSignature($payload));

    return $this->captchaData($token, $a, $b);
  }

  /**
   * Восстанавливает пример из уже выданного токена (если он валиден).
   *
   * Нужно при повторном показе формы после ошибки или при POST без кэша
   * формы: пользователь должен видеть тот же пример, на который отвечал,
   * а не новый вопрос с прежним ответом. Подпись HMAC не даёт подменить
   * пример, срок жизни ограничен.
   *
   * @return array{token: string, question: \Drupal\Core\Render\Markup, hint: string}|null
   *   Данные примера или NULL, если токен битый/просрочен/от другого опроса.
   */
  public function captchaFromToken(int $nid, string $token): ?array {
    $parsed = $this->parseCaptchaToken($nid, $token);
    if ($parsed === NULL) {
      return NULL;
    }
    return $this->captchaData($token, $parsed['a'], $parsed['b']);
  }

  /**
   * Собирает данные примера для вывода.
   *
   * @return array{token: string, question: \Drupal\Core\Render\Markup, hint: string}
   *   Токен, вопрос и подсказка.
   */
  private function captchaData(string $token, int $a, int $b): array {
    return [
      'token' => $token,
      'question' => Markup::create((string) $this->t('Проверка: сколько будет <span class="ast-captcha__expr">@a + @b</span>?', ['@a' => $a, '@b' => $b])),
      'hint' => (string) $this->t('Введите число цифрами. Пример нужен, чтобы защитить опрос от накрутки.'),
    ];
  }

  /**
   * Проверяет ответ на пример и подпись токена.
   *
   * @return string
   *   ok - верно; empty - пустой ответ; expired - токен просрочен или битый;
   *   wrong - неверный ответ.
   */
  public function validateCaptcha(int $nid, string $token, string $answer): string {
    $answer = trim($answer);
    if ($answer === '') {
      return 'empty';
    }
    if (preg_match('/^\d{1,3}$/', $answer) !== 1) {
      return 'wrong';
    }
    $parsed = $this->parseCaptchaToken($nid, $token);
    if ($parsed === NULL) {
      return 'expired';
    }
    return (int) $answer === $parsed['a'] + $parsed['b'] ? 'ok' : 'wrong';
  }

  /**
   * Проверяет подпись, срок и привязку токена к опросу.
   *
   * @return array{a: int, b: int}|null
   *   Числа примера или NULL, если токен недействителен.
   */
  private function parseCaptchaToken(int $nid, string $token): ?array {
    if (substr_count($token, '.') !== 1) {
      return NULL;
    }
    [$payloadEncoded, $signatureEncoded] = explode('.', $token, 2);
    $payload = $this->base64UrlDecode($payloadEncoded);
    $signature = $this->base64UrlDecode($signatureEncoded);
    if ($payload === '' || $signature === '') {
      return NULL;
    }
    if (!hash_equals($this->captchaSignature($payload), $signature)) {
      return NULL;
    }
    $parts = explode('|', $payload);
    if (count($parts) !== 4) {
      return NULL;
    }
    [$tokenNid, $a, $b, $expires] = $parts;
    if (!ctype_digit($tokenNid) || !ctype_digit($a) || !ctype_digit($b) || !ctype_digit($expires)) {
      return NULL;
    }
    if ((int) $tokenNid !== $nid || (int) $expires < (int) $this->time->getRequestTime()) {
      return NULL;
    }
    return ['a' => (int) $a, 'b' => (int) $b];
  }

  /**
   * Подпись HMAC для payload проверочного примера.
   */
  private function captchaSignature(string $payload): string {
    $key = hash('sha256', Settings::getHashSalt() . '|astro_poll|captcha', TRUE);
    return hash_hmac('sha256', $payload, $key, TRUE);
  }

  /**
   * Русская форма слова для числа: 1 голос, 2 голоса, 5 голосов.
   */
  private function pluralize(int $number, string $one, string $few, string $many): string {
    $mod10 = abs($number) % 10;
    $mod100 = abs($number) % 100;
    if ($mod10 === 1 && $mod100 !== 11) {
      return $one;
    }
    if ($mod10 >= 2 && $mod10 <= 4 && ($mod100 < 12 || $mod100 > 14)) {
      return $few;
    }
    return $many;
  }

  /**
   * Загружает все строки голосов опроса.
   *
   * @return array<int, \Drupal\astro_poll\Entity\PollVote>
   *   Голоса.
   */
  private function loadVotes(NodeInterface $node): array {
    $storage = $this->entityTypeManager->getStorage('poll_vote');
    try {
      $ids = $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('poll', (int) $node->id())
        ->execute();
      if ($ids === []) {
        return [];
      }
      $votes = $storage->loadMultiple($ids);
    }
    catch (\Throwable $e) {
      $this->logger->error('Опрос @nid: не удалось загрузить голоса: @message', [
        '@nid' => $node->id(),
        '@message' => $e->getMessage(),
      ]);
      return [];
    }

    return array_values(array_filter($votes, static fn ($vote): bool => $vote instanceof PollVote));
  }

  /**
   * Считает голоса по вариантам и уникальных голосующих.
   *
   * @param array<int, \Drupal\astro_poll\Entity\PollVote> $votes
   *   Голоса.
   *
   * @return array{0: array<int, int>, 1: array<string, bool>, 2: int}
   *   Счётчики по индексам, уникальные голосующие, число строк-голосов.
   */
  private function collectVotes(array $votes): array {
    $counts = [];
    $voters = [];
    foreach ($votes as $vote) {
      $index = $vote->getOptionIndex();
      $counts[$index] = ($counts[$index] ?? 0) + 1;
      $voters[$this->voterIdentity($vote->getUserId(), $vote->getVoterKey(), $vote->getIpHash())] = TRUE;
    }
    return [$counts, $voters, count($votes)];
  }

  /**
   * Идентичность голосующего для подсчёта уникальных.
   */
  private function voterIdentity(int $uid, string $voterKey, string $ipHash): string {
    if ($uid > 0) {
      return 'u:' . $uid;
    }
    if ($voterKey !== '') {
      return 'a:' . $voterKey;
    }
    return 'a:ip:' . $ipHash;
  }

  /**
   * Разбирает дату-границу из поля datetime.
   *
   * @return array{ts: int, label: string, iso: string, raw: string, date_only: bool}|null
   *   Граница или NULL, если поле пустое/битое.
   */
  private function dateBoundary(NodeInterface $node, string $field, bool $isEnd): ?array {
    if (!$node->hasField($field) || $node->get($field)->isEmpty()) {
      return NULL;
    }
    $raw = trim((string) ($node->get($field)->value ?? ''));
    if ($raw === '') {
      return NULL;
    }

    $moscow = new \DateTimeZone('Europe/Moscow');
    $utc = new \DateTimeZone('UTC');

    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) === 1) {
      $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $raw, $moscow);
      if ($dt === FALSE || $dt->format('Y-m-d') !== $raw) {
        return NULL;
      }
      if ($isEnd) {
        $dt = $dt->setTime(23, 59, 59);
      }
      $ts = $dt->getTimestamp();
      return [
        'ts' => $ts,
        'label' => $this->formatMoscowDate($ts, TRUE),
        'iso' => $raw,
        'raw' => $raw,
        'date_only' => TRUE,
      ];
    }

    try {
      $dt = new \DateTimeImmutable($raw, $utc);
    }
    catch (\Throwable) {
      return NULL;
    }
    $ts = $dt->getTimestamp();
    return [
      'ts' => $ts,
      'label' => $this->formatMoscowDate($ts, FALSE),
      'iso' => $dt->setTimezone($moscow)->format('c'),
      'raw' => $raw,
      'date_only' => FALSE,
    ];
  }

  /**
   * Дата в Europe/Moscow: «20 декабря 2026» или «20 декабря 2026, 15:00».
   */
  private function formatMoscowDate(int $timestamp, bool $dateOnly): string {
    $dt = (new \DateTimeImmutable('@' . $timestamp))->setTimezone(new \DateTimeZone('Europe/Moscow'));
    $label = $dt->format('j') . ' ' . (self::MONTHS[(int) $dt->format('n')] ?? $dt->format('F')) . ' ' . $dt->format('Y');
    if (!$dateOnly) {
      $label .= ', ' . $dt->format('H:i');
    }
    return $label;
  }

  /**
   * Текущий запрос или синтетический запрос для CLI.
   */
  private function currentRequest(): Request {
    return $this->requestStack->getCurrentRequest() ?? Request::createFromGlobals();
  }

  /**
   * Токен из cookie, если он корректного формата.
   */
  private function cookieToken(Request $request, int $nid): string {
    $value = $request->cookies->get($this->cookieName($nid));
    return is_string($value) && preg_match(self::TOKEN_PATTERN, $value) === 1 ? $value : '';
  }

  /**
   * Случайный токен для cookie (32 hex-символа).
   */
  private function generateToken(): string {
    return bin2hex(random_bytes(16));
  }

  /**
   * HMAC-хеш IP с солью сайта; сырой IP нигде не сохраняется.
   */
  private function ipHash(Request $request): string {
    $ip = (string) ($request->getClientIp() ?? '');
    $salt = Settings::getHashSalt();
    if ($salt === '') {
      $salt = (string) Settings::get('hash_salt', 'astro_poll_ip');
    }
    return hash('sha256', $salt . '|astro_poll|ip|' . $ip);
  }

  /**
   * Base64url без padding.
   */
  private function base64UrlEncode(string $value): string {
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
  }

  /**
   * Base64url-декодирование; пустая строка при ошибке.
   */
  private function base64UrlDecode(string $value): string {
    $remainder = strlen($value) % 4;
    if ($remainder > 0) {
      $value .= str_repeat('=', 4 - $remainder);
    }
    $decoded = base64_decode(strtr($value, '-_', '+/'), TRUE);
    return is_string($decoded) ? $decoded : '';
  }

}
