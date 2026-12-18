<?php

declare(strict_types=1);

namespace Drupal\astro_community\Service;

use Drupal\Component\Utility\Html;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\user\UserInterface;

/**
 * Находит @упоминания и превращает их в ссылки на профили.
 *
 * Имена пользователей ищутся по точному совпадению; неизвестные @... остаются
 * обычным текстом. Упоминания внутри существующих ссылок, <code>, <pre>,
 * <script> и <style> не трогаются, атрибуты HTML тоже не затрагиваются.
 */
final class MentionResolver {

  /**
   * Шаблон кандидата в упоминания.
   *
   * Перед @ не должно быть буквы, цифры, подчёркивания или второго @, чтобы
   * не превращать в ссылку части e-mail и уже готовые упоминания.
   */
  private const PATTERN = '/(?<![\p{L}\p{N}_@])@([\p{L}\p{N}_][\p{L}\p{N}_.-]*(?: [\p{Lu}][\p{L}\p{N}_.-]*)?)/u';

  /**
   * XPath текстовых узлов, где допустимы упоминания.
   */
  private const XPATH_TEXT_NODES = '//text()[not(ancestor::a) and not(ancestor::code) and not(ancestor::pre) and not(ancestor::script) and not(ancestor::style)]';

  /**
   * Кэш найденных пользователей в рамках запроса.
   *
   * @var array<string, \Drupal\user\UserInterface|null>
   */
  private array $userCache = [];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly LoggerChannelInterface $logger,
  ) {}

  /**
   * Находит пользователя по имени из упоминания.
   *
   * Сначала пробует имя целиком, затем отбрасывает завершающую пунктуацию
   * (точку, запятую и т.п.), чтобы @nick. в конце предложения находился.
   */
  public function resolveName(string $candidate): ?UserInterface {
    $candidate = ltrim(trim($candidate), '@');
    if ($candidate === '') {
      return NULL;
    }

    $variants = [$candidate];
    $trimmed = rtrim($candidate, '.,;:!?)]}');
    if ($trimmed !== '' && $trimmed !== $candidate) {
      $variants[] = $trimmed;
    }

    foreach ($variants as $variant) {
      if (!array_key_exists($variant, $this->userCache)) {
        $user = user_load_by_name($variant);
        $this->userCache[$variant] = $user instanceof UserInterface ? $user : NULL;
      }
      $user = $this->userCache[$variant];
      if ($user instanceof UserInterface && $user->isActive()) {
        return $user;
      }
    }

    return NULL;
  }

  /**
   * Возвращает ID пользователей, упомянутых в тексте или HTML.
   *
   * @return int[]
   *   Уникальные ID активных пользователей в порядке появления.
   */
  public function extractUserIds(string $text): array {
    if ($text === '' || !str_contains($text, '@')) {
      return [];
    }

    $uids = [];
    try {
      $dom = Html::load($text);
      $xpath = new \DOMXPath($dom);
      $nodes = $xpath->query(self::XPATH_TEXT_NODES);
      if ($nodes === FALSE) {
        return [];
      }
      foreach ($nodes as $node) {
        if (!$node instanceof \DOMText) {
          continue;
        }
        foreach ($this->findCandidates((string) $node->nodeValue) as $candidate) {
          $user = $this->resolveName($candidate);
          if ($user !== NULL) {
            $uids[(int) $user->id()] = (int) $user->id();
          }
        }
      }
    }
    catch (\Throwable $e) {
      $this->logger->warning('Не удалось разобрать упоминания: @message', ['@message' => $e->getMessage()]);
    }

    return array_values($uids);
  }

  /**
   * Заменяет @упоминания в HTML ссылками на профили.
   *
   * @return array{html: string, uids: int[]}
   *   Новый HTML и список ID упомянутых пользователей.
   */
  public function replaceMentions(string $html): array {
    $result = ['html' => $html, 'uids' => []];
    if ($html === '' || !str_contains($html, '@')) {
      return $result;
    }

    try {
      $dom = Html::load($html);
      $xpath = new \DOMXPath($dom);
      $nodes = $xpath->query(self::XPATH_TEXT_NODES);
      if ($nodes === FALSE || $nodes->length === 0) {
        return $result;
      }

      $changed = FALSE;
      $uids = [];
      foreach (iterator_to_array($nodes, FALSE) as $node) {
        if (!$node instanceof \DOMText) {
          continue;
        }
        $value = (string) $node->nodeValue;
        if (!str_contains($value, '@')) {
          continue;
        }
        $parts = preg_split(self::PATTERN, $value, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (!is_array($parts) || count($parts) < 2) {
          continue;
        }

        $fragment = $dom->createDocumentFragment();
        $replaced = FALSE;
        foreach ($parts as $index => $part) {
          if ($index % 2 === 0) {
            if ($part !== '') {
              $fragment->appendChild($dom->createTextNode($part));
            }
            continue;
          }

          $user = $this->resolveName($part);
          if ($user === NULL) {
            $fragment->appendChild($dom->createTextNode('@' . $part));
            continue;
          }

          $replaced = TRUE;
          $changed = TRUE;
          $uid = (int) $user->id();
          $uids[$uid] = $uid;
          $link = $dom->createElement('a');
          $link->setAttribute('href', Url::fromRoute('entity.user.canonical', ['user' => $uid])->toString());
          $link->setAttribute('class', 'ast-mention');
          $link->setAttribute('title', (string) new TranslatableMarkup('Профиль читателя @name', ['@name' => $user->getDisplayName()]));
          $link->appendChild($dom->createTextNode('@' . $user->getAccountName()));
          $fragment->appendChild($link);
        }

        if ($replaced && $node->parentNode !== NULL) {
          $node->parentNode->replaceChild($fragment, $node);
        }
      }

      if ($changed) {
        $result['html'] = Html::serialize($dom);
        $result['uids'] = array_values($uids);
      }
    }
    catch (\Throwable $e) {
      // Фильтр не должен ронять страницу: при ошибке оставляем текст как есть.
      $this->logger->warning('Не удалось обработать упоминания: @message', ['@message' => $e->getMessage()]);
    }

    return $result;
  }

  /**
   * Ищет кандидатов в строке текста.
   *
   * @return string[]
   *   Найденные имена без @.
   */
  private function findCandidates(string $text): array {
    if (!str_contains($text, '@')) {
      return [];
    }
    if (!preg_match_all(self::PATTERN, $text, $matches)) {
      return [];
    }

    return array_values(array_unique($matches[1] ?? []));
  }

}
