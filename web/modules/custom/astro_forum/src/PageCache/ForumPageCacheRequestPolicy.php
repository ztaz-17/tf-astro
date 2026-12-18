<?php

declare(strict_types=1);

namespace Drupal\astro_forum\PageCache;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\PageCache\RequestPolicyInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Запрещает внутренний page cache для страниц форума.
 *
 * Page cache проверяется до маршрутизации и до запуска кода модуля, поэтому
 * kill switch или response policy не спасают от уже сохранённых HIT-ответов.
 * Этот request policy отключает и чтение, и запись page cache для:
 * - /forum и всех /forum/... (индекс, форумы, поиск, темы по ЧПУ, /forum/topics);
 * - /node/{nid} и /node/{nid}/... для материалов типа forum_topic.
 *
 * Учитывает base path (/tf/ на VDS): pathInfo обычно уже без него, но
 * дополнительно проверяем путь как есть и со срезанным base path.
 */
final class ForumPageCacheRequestPolicy implements RequestPolicyInterface {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function check(Request $request) {
    foreach ($this->candidatePaths($request) as $path) {
      if ($path === '/forum' || str_starts_with($path, '/forum/')) {
        return static::DENY;
      }
      if (preg_match('#^/node/(\d+)(?:/|$)#', $path, $matches)) {
        $node = $this->entityTypeManager->getStorage('node')->load((int) $matches[1]);
        if ($node && $node->bundle() === 'forum_topic') {
          return static::DENY;
        }
      }
    }

    return NULL;
  }

  /**
   * Возвращает нормализованные варианты пути запроса.
   *
   * @return string[]
   *   Пути с ведущим слешем, без base path.
   */
  private function candidatePaths(Request $request): array {
    $raw = [];
    $pathInfo = $request->getPathInfo();
    if (is_string($pathInfo) && $pathInfo !== '') {
      $raw[] = $pathInfo;
    }
    $requestUri = $request->getRequestUri();
    $uriPath = parse_url($requestUri, PHP_URL_PATH);
    if (is_string($uriPath) && $uriPath !== '') {
      $raw[] = $uriPath;
    }

    // Срезаем base path, если он остался в пути или если pathInfo уже без него.
    $prefixes = [];
    foreach ([$request->getBasePath(), $request->getBaseUrl()] as $prefix) {
      if (is_string($prefix) && $prefix !== '' && $prefix !== '/') {
        $prefixes[] = '/' . trim($prefix, '/');
      }
    }
    if (function_exists('base_path')) {
      try {
        $drupalBase = base_path();
        if (is_string($drupalBase) && trim($drupalBase, '/') !== '') {
          $prefixes[] = '/' . trim($drupalBase, '/');
        }
      }
      catch (\Throwable $e) {
        // Ничего не делаем: это лишь дополнительный вариант пути.
      }
    }

    $paths = [];
    foreach ($raw as $path) {
      $paths[] = $this->normalize($path);
      foreach ($prefixes as $prefix) {
        if (str_starts_with($path, $prefix)) {
          $paths[] = $this->normalize(substr($path, strlen($prefix)));
        }
      }
    }

    // Языковой префикс вида /en/forum или /en/node/28: снимаем его, чтобы
    // policy не зависела от настроек языковой префиксации.
    foreach ($paths as $path) {
      if (preg_match('#^/[a-z]{2}(/forum(?:/|$)|/node/\d+(?:/|$))#', $path, $matches)) {
        $paths[] = $this->normalize($matches[1]);
      }
    }

    return array_values(array_unique($paths));
  }

  /**
   * Нормализует путь: ведущий слеш, без двойных слешей и URL-кодирования.
   */
  private function normalize(string $path): string {
    $path = rawurldecode($path);
    $path = '/' . ltrim($path, '/');
    $path = preg_replace('#/+#', '/', $path) ?? $path;
    return $path;
  }

}
