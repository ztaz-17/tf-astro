<?php

declare(strict_types=1);

namespace Drupal\astro_forum\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\PrivateKey;
use Drupal\Core\Render\Markup;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\node\NodeInterface;
use Drupal\user\UserDataInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Правила форума, капча, антифлуд, дубли и проверка просмотров.
 */
final class ForumGuard {

  use StringTranslationTrait;

  /**
   * Время жизни капчи, секунд.
   */
  private const CAPTCHA_TTL = 7200;

  /**
   * Настройки по умолчанию (если конфиг ещё не создан).
   */
  private const DEFAULTS = [
    'min_title' => 10,
    'min_body' => 30,
    'max_links' => 2,
    'stop_words' => [],
    'flood_limit' => 3,
    'flood_window' => 300,
    'duplicate_window' => 300,
    'topic_captcha' => TRUE,
    'rules_version' => '1',
  ];

  /**
   * Конструктор.
   */
  public function __construct(
    private readonly ForumManager $manager,
    private readonly UserDataInterface $userData,
    private readonly FloodInterface $flood,
    private readonly PrivateKey $privateKey,
    private readonly TimeInterface $time,
    private readonly TranslationInterface $translation,
    private readonly LoggerInterface $logger,
  ) {
    $this->setStringTranslation($translation);
  }

  /**
   * Настройки форума.
   *
   * @return array<string, mixed>
   *   Настройки.
   */
  public function settings(): array {
    return $this->manager->getSettings();
  }

  /**
   * Текущая версия правил.
   */
  public function rulesVersion(): string {
    return (string) ($this->settings()['rules_version'] ?? '1');
  }

  /**
   * Принял ли пользователь текущую версию правил.
   */
  public function hasAcceptedRules(int $uid): bool {
    if ($uid <= 0) {
      return FALSE;
    }
    $value = $this->userData->get('astro_forum', $uid, 'rules_accepted');
    if ($value === TRUE) {
      return TRUE;
    }
    if (is_array($value)) {
      return (string) ($value['version'] ?? '') === $this->rulesVersion();
    }

    return FALSE;
  }

  /**
   * Было ли согласие с правилами раньше (для подсказки об обновлении правил).
   */
  public function hasRulesRecord(int $uid): bool {
    if ($uid <= 0) {
      return FALSE;
    }

    return $this->userData->get('astro_forum', $uid, 'rules_accepted') !== NULL;
  }

  /**
   * Запоминает согласие с текущей версией правил.
   */
  public function acceptRules(int $uid): void {
    if ($uid <= 0) {
      return;
    }
    $this->userData->set('astro_forum', $uid, 'rules_accepted', [
      'version' => $this->rulesVersion(),
      'accepted' => $this->time->getCurrentTime(),
    ]);
  }

  /**
   * Строит арифметическую капчу с HMAC-подписью токена.
   *
   * @return array{token: string, question: Markup, aria: string, hint: string, placeholder: string}
   *   Данные капчи.
   */
  public function buildCaptcha(): array {
    $a = random_int(2, 9);
    $b = random_int(1, 9);
    $expires = $this->time->getCurrentTime() + self::CAPTCHA_TTL;
    $payload = 'topic|' . $a . '|' . $b . '|' . $expires;
    $token = $this->base64UrlEncode($payload) . '.' . $this->base64UrlEncode($this->sign($payload));

    return $this->captchaData($token, $a, $b);
  }

  /**
   * Восстанавливает пример из выданного токена (при ошибке формы).
   *
   * @return array{token: string, question: Markup, aria: string, hint: string, placeholder: string}|null
   *   Данные капчи или NULL.
   */
  public function captchaFromToken(string $token): ?array {
    $parsed = $this->parseToken($token);
    if ($parsed === NULL) {
      return NULL;
    }

    return $this->captchaData($token, $parsed['a'], $parsed['b']);
  }

  /**
   * Проверяет ответ на пример.
   *
   * @return string
   *   ok, empty, expired или wrong.
   */
  public function validateCaptcha(string $token, string $answer): string {
    $answer = trim($answer);
    if ($answer === '') {
      return 'empty';
    }
    if (preg_match('/^\d{1,3}$/', $answer) !== 1) {
      return 'wrong';
    }
    $parsed = $this->parseToken($token);
    if ($parsed === NULL) {
      return 'expired';
    }

    return (int) $answer === ($parsed['a'] + $parsed['b']) ? 'ok' : 'wrong';
  }

  /**
   * Число ссылок в тексте.
   */
  public function countLinks(string $raw): int {
    $count = preg_match_all('~https?://|www\.~iu', $raw);

    return (int) $count;
  }

  /**
   * Есть ли в тексте стоп-слова из настроек.
   */
  public function hasStopWords(string $text): bool {
    $words = (array) ($this->settings()['stop_words'] ?? []);
    foreach ($words as $word) {
      $word = trim((string) $word);
      if ($word !== '' && mb_stripos($text, $word, 0, 'UTF-8') !== FALSE) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Разрешено ли пользователю создавать тему (антифлуд).
   */
  public function isFloodAllowed(int $uid): bool {
    $settings = $this->settings();
    $limit = max(1, (int) $settings['flood_limit']);
    $window = max(1, (int) $settings['flood_window']);

    return $this->flood->isAllowed('astro_forum_topic', $limit, $window, $this->floodIdentifier($uid));
  }

  /**
   * Регистрирует создание темы в антифлуде.
   */
  public function registerFlood(int $uid): void {
    $window = max(1, (int) ($this->settings()['flood_window'] ?? 300));
    try {
      $this->flood->register('astro_forum_topic', $window, $this->floodIdentifier($uid));
    }
    catch (\Throwable $e) {
      $this->logger->warning('Не удалось записать событие антифлуда форума: @message', ['@message' => $e->getMessage()]);
    }
  }

  /**
   * Похожая тема уже создавалась этим пользователем недавно.
   */
  public function isDuplicate(string $title, string $body, int $uid, ?int $excludeNid = NULL): bool {
    $window = (int) ($this->settings()['duplicate_window'] ?? 300);
    if ($window <= 0 || $uid <= 0) {
      return FALSE;
    }
    $now = $this->time->getCurrentTime();
    $titleNorm = mb_strtolower(trim($title), 'UTF-8');
    $bodyNorm = mb_strtolower(trim($this->manager->plainText($body)), 'UTF-8');
    try {
      $storage = \Drupal::entityTypeManager()->getStorage('node');
      $query = $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('type', ForumManager::BUNDLE)
        ->condition('uid', $uid)
        ->condition('created', $now - $window, '>=');
      if ($excludeNid !== NULL && $excludeNid > 0) {
        $query->condition('nid', $excludeNid, '<>');
      }
      $ids = $query->execute();
      if ($ids === []) {
        return FALSE;
      }
      foreach ($storage->loadMultiple($ids) as $node) {
        if (!$node instanceof NodeInterface) {
          continue;
        }
        $existingTitle = mb_strtolower(trim((string) $node->label()), 'UTF-8');
        $existingBody = mb_strtolower(trim($this->manager->plainText((string) ($node->get('field_forum_body')->value ?? ''))), 'UTF-8');
        if ($existingTitle === $titleNorm || ($existingBody !== '' && $existingBody === $bodyNorm)) {
          return TRUE;
        }
      }
    }
    catch (\Throwable $e) {
      $this->logger->warning('Не удалось проверить дубли тем: @message', ['@message' => $e->getMessage()]);
    }

    return FALSE;
  }

  /**
   * Считать ли просмотр темы (не боты, не модераторы, не превью).
   */
  public function shouldCountView(NodeInterface $node, AccountInterface $account, ?Request $request): bool {
    if ($request === NULL || $request->getMethod() !== 'GET') {
      return FALSE;
    }
    if (!$node->isPublished() || !empty($node->in_preview)) {
      return FALSE;
    }
    if ($account->hasPermission('moderate forum')) {
      return FALSE;
    }
    $userAgent = strtolower((string) $request->headers->get('User-Agent', ''));
    if ($userAgent === '') {
      return FALSE;
    }
    if (preg_match('/bot|crawler|spider|slurp|yandex|googlebot|bingbot|duckduckbot|baiduspider|facebookexternalhit|twitterbot|telegrambot|whatsapp|curl|wget|python|httpclient|headless|phantomjs|lighthouse|pagespeed|validator|monitor|feedfetcher/i', $userAgent) === 1) {
      return FALSE;
    }

    return TRUE;
  }

  /**
   * Идентификатор антифлуда: пользователь или IP для гостя.
   */
  private function floodIdentifier(int $uid): string {
    if ($uid > 0) {
      return 'uid:' . $uid;
    }
    try {
      $ip = \Drupal::request()->getClientIp() ?? '';
    }
    catch (\Throwable $e) {
      $ip = '';
    }

    return 'ip:' . ($ip !== '' ? $ip : 'unknown');
  }

  /**
   * Данные капчи для вывода.
   *
   * @return array{token: string, question: Markup, aria: string, hint: string, placeholder: string}
   *   Данные капчи.
   */
  private function captchaData(string $token, int $a, int $b): array {
    return [
      'token' => $token,
      'question' => Markup::create((string) $this->t('Сколько будет <span class="ast-captcha__expr">@a + @b</span>?', ['@a' => $a, '@b' => $b])),
      'aria' => (string) $this->t('Проверочный пример: сколько будет @a плюс @b', ['@a' => $a, '@b' => $b]),
      'hint' => (string) $this->t('Введите ответ цифрами. Пример нужен, чтобы защитить форум от спама. Он показывается при создании темы.'),
      'placeholder' => (string) $this->t('Ответ'),
    ];
  }

  /**
   * Проверяет подпись, срок и формат токена.
   *
   * @return array{a: int, b: int}|null
   *   Числа примера или NULL.
   */
  private function parseToken(string $token): ?array {
    if (substr_count($token, '.') !== 1) {
      return NULL;
    }
    [$payloadEncoded, $signatureEncoded] = explode('.', $token, 2);
    $payload = $this->base64UrlDecode($payloadEncoded);
    $signature = $this->base64UrlDecode($signatureEncoded);
    if ($payload === NULL || $signature === NULL) {
      return NULL;
    }
    $expected = $this->sign($payload);
    if (!hash_equals($expected, $signature)) {
      return NULL;
    }
    $parts = explode('|', $payload);
    if (count($parts) !== 4 || $parts[0] !== 'topic') {
      return NULL;
    }
    $a = (int) $parts[1];
    $b = (int) $parts[2];
    $expires = (int) $parts[3];
    if ($a < 1 || $a > 20 || $b < 1 || $b > 20 || $expires < $this->time->getCurrentTime()) {
      return NULL;
    }

    return ['a' => $a, 'b' => $b];
  }

  /**
   * HMAC-подпись payload.
   */
  private function sign(string $payload): string {
    return hash_hmac('sha256', 'astro_forum_captcha|' . $payload, $this->privateKey->get(), TRUE);
  }

  /**
   * Base64 URL-safe кодирование.
   */
  private function base64UrlEncode(string $value): string {
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
  }

  /**
   * Base64 URL-safe декодирование.
   */
  private function base64UrlDecode(string $value): ?string {
    $remainder = strlen($value) % 4;
    if ($remainder > 0) {
      $value .= str_repeat('=', 4 - $remainder);
    }
    $decoded = base64_decode(strtr($value, '-_', '+/'), TRUE);

    return $decoded === FALSE ? NULL : $decoded;
  }

}
