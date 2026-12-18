<?php

declare(strict_types=1);

namespace Drupal\astro_public;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Url;
use Drupal\link\LinkItemInterface;
use Drupal\node\NodeInterface;
use Drupal\path_alias\AliasManagerInterface;

/**
 * Строит ссылки для витрины и публичных страниц.
 *
 * Внутренние ссылки проходят через Url::fromRoute()/fromUserInput() и потому
 * учитывают base path (/tf/). UTM-метки добавляются только к внешним
 * http(s)-ссылкам магазина. Внешние ссылки помечаются флагом external, чтобы
 * шаблоны могли поставить target="_blank" и rel="noopener noreferrer".
 */
final class LinkBuilder {

  /**
   * Схемы, для которых ссылка считается внешней веб-ссылкой.
   */
  private const WEB_SCHEMES = ['http', 'https'];

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly AliasManagerInterface $aliasManager,
  ) {}

  /**
   * Возвращает значение настройки astro_public.settings.
   */
  public function getSetting(string $key, mixed $default = NULL): mixed {
    $value = $this->configFactory->get('astro_public.settings')->get($key);
    return $value ?? $default;
  }

  /**
   * Разрешает путь или URL из настройки в ссылку для шаблона.
   *
   * @param string $value
   *   Внешний URL (https://...), внутренний путь (/offer) или путь без
   *   ведущего слеша (offer).
   * @param string|null $utmContent
   *   Значение utm_content для этой ссылки; NULL - взять из настройки.
   * @param bool $utm
   *   Добавлять ли UTM к внешним ссылкам.
   *
   * @return array{url: string, external: bool}|null
   *   Ссылка либо NULL, если значение пустое или некорректное.
   */
  public function resolve(string $value, ?string $utmContent = NULL, bool $utm = TRUE): ?array {
    $value = trim($value);
    if ($value === '') {
      return NULL;
    }

    try {
      if (str_starts_with($value, '//')) {
        $url = Url::fromUri('https:' . $value);
      }
      elseif (preg_match('#^[a-z][a-z0-9+.-]*:#i', $value)) {
        $url = Url::fromUri($value);
      }
      else {
        $url = Url::fromUserInput('/' . ltrim($value, '/'));
      }
    }
    catch (\Throwable) {
      return NULL;
    }

    return $this->finalize($url, $utmContent, $utm);
  }

  /**
   * Разрешает значение поля-ссылки (field_shop_link) в ссылку для шаблона.
   */
  public function resolveFieldLink(?LinkItemInterface $item, ?string $utmContent = NULL): ?array {
    if ($item === NULL) {
      return NULL;
    }
    try {
      $url = $item->getUrl();
    }
    catch (\Throwable) {
      return NULL;
    }

    return $this->finalize($url, $utmContent, TRUE);
  }

  /**
   * Ссылка в магазин: конкретная карточка/комплект или базовый URL магазина.
   *
   * @param string|null $override
   *   Своя ссылка (поле книги или package.url). Пусто - базовый URL магазина.
   * @param string|null $utmContent
   *   utm_content для ссылки. NULL - общее значение из настройки.
   */
  public function getStoreLink(?string $override = NULL, ?string $utmContent = NULL): ?array {
    $value = trim((string) ($override ?? ''));
    if ($value === '') {
      $value = trim((string) $this->getSetting('shop_base_url', ''));
    }
    if ($value === '') {
      return NULL;
    }

    return $this->resolve($value, $utmContent, TRUE);
  }

  /**
   * Ссылка на оферту из настроек (без UTM).
   */
  public function getOfferLink(): ?array {
    return $this->resolve((string) $this->getSetting('offer_url', ''), NULL, FALSE);
  }

  /**
   * Ссылка на политику конфиденциальности из настроек (без UTM).
   */
  public function getPrivacyLink(): ?array {
    return $this->resolve((string) $this->getSetting('privacy_url', ''), NULL, FALSE);
  }

  /**
   * Внутренняя ссылка на маршрут с запасным путём, если маршрута ещё нет.
   *
   * @param string $routeName
   *   Имя маршрута.
   * @param array $parameters
   *   Параметры маршрута.
   * @param array $options
   *   Опции Url::fromRoute() (например, fragment).
   * @param string|null $fallbackPath
   *   Внутренний путь на случай, если маршрут не существует.
   *
   * @return array{url: string, external: bool}|null
   *   Ссылка либо NULL.
   */
  public function routeLink(string $routeName, array $parameters = [], array $options = [], ?string $fallbackPath = NULL): ?array {
    try {
      $url = Url::fromRoute($routeName, $parameters, $options);
      return ['url' => $url->toString(), 'external' => FALSE];
    }
    catch (\Throwable) {
      if ($fallbackPath !== NULL && $fallbackPath !== '') {
        return $this->resolve($fallbackPath, NULL, FALSE);
      }
      return NULL;
    }
  }

  /**
   * Ссылка на внутренний путь по алиасу, если он ведёт на опубликованную page.
   *
   * Нужна для ссылок на /contacts, /help и соседние документы: если страницы
   * ещё нет, ссылку не показываем, чтобы не вести на 404.
   *
   * @param string $alias
   *   Алиас с ведущим слешем (/contacts).
   * @param bool $onlyPublishedPage
   *   Требовать, чтобы алиас вёл на опубликованную страницу (page).
   *
   * @return array{url: string, external: bool}|null
   *   Ссылка либо NULL, если страницы нет.
   */
  public function aliasLink(string $alias, bool $onlyPublishedPage = TRUE): ?array {
    $alias = '/' . ltrim(trim($alias), '/');
    if ($alias === '/') {
      return NULL;
    }

    try {
      $path = $this->aliasManager->getPathByAlias($alias);
    }
    catch (\Throwable) {
      return NULL;
    }
    if (!is_string($path) || $path === $alias || !str_starts_with($path, '/node/')) {
      return NULL;
    }

    $nid = (int) substr($path, strlen('/node/'));
    if ($nid <= 0) {
      return NULL;
    }

    if ($onlyPublishedPage) {
      $node = $this->entityTypeManager->getStorage('node')->load($nid);
      if (!$node instanceof NodeInterface || $node->bundle() !== 'page' || !$node->isPublished()) {
        return NULL;
      }
    }

    try {
      return [
        'url' => Url::fromUserInput($alias)->toString(),
        'external' => FALSE,
      ];
    }
    catch (\Throwable) {
      return NULL;
    }
  }

  /**
   * Возвращает нормализованный алиас узла (с ведущим слешем).
   *
   * Если у узла нет алиаса, возвращается системный путь /node/{nid}.
   */
  public function aliasForNode(NodeInterface $node): string {
    try {
      $alias = (string) $this->aliasManager->getAliasByPath('/node/' . $node->id());
    }
    catch (\Throwable) {
      $alias = '/node/' . $node->id();
    }

    return '/' . trim($alias, '/');
  }

  /**
   * UTM-параметры из настроек; переданный utm_content имеет приоритет.
   *
   * @param string|null $content
   *   utm_content для конкретной ссылки; NULL - значение из настройки.
   *
   * @return array<string, string>
   *   Непустые UTM-параметры.
   */
  public function utmParams(?string $content = NULL): array {
    $params = [];
    foreach (['utm_source', 'utm_medium', 'utm_campaign'] as $key) {
      $value = trim((string) $this->getSetting($key, ''));
      if ($value !== '') {
        $params[$key] = $value;
      }
    }

    $content = $content !== NULL ? trim($content) : trim((string) $this->getSetting('utm_content', ''));
    if ($content !== '') {
      $params['utm_content'] = $content;
    }

    return $params;
  }

  /**
   * Добавляет UTM к внешней веб-ссылке, сохраняя её существующие параметры.
   *
   * Внутренние ссылки и не-http(s) схемы (mailto, tel) не меняются.
   */
  public function applyUtm(Url $url, ?string $content = NULL): Url {
    if (!$this->isWebExternal($url)) {
      return $url;
    }
    $params = $this->utmParams($content);
    if ($params === []) {
      return $url;
    }

    $query = $url->getOption('query');
    $query = is_array($query) ? $query : [];
    foreach ($params as $key => $value) {
      $query[$key] = $value;
    }

    return $url->mergeOptions(['query' => $query]);
  }

  /**
   * Приводит Url к массиву для шаблона и добавляет UTM при необходимости.
   *
   * @return array{url: string, external: bool}|null
   *   Ссылка либо NULL, если Url не удалось сгенерировать.
   */
  private function finalize(Url $url, ?string $utmContent, bool $utm): ?array {
    $external = $this->isWebExternal($url);
    if ($utm && $external) {
      $url = $this->applyUtm($url, $utmContent);
    }

    try {
      return [
        'url' => $url->toString(),
        'external' => $external,
      ];
    }
    catch (\Throwable) {
      return NULL;
    }
  }

  /**
   * Внешняя ли это веб-ссылка (http/https), а не внутренний путь и не mailto.
   */
  private function isWebExternal(Url $url): bool {
    if (!$url->isExternal()) {
      return FALSE;
    }
    $scheme = strtolower((string) parse_url($url->getUri(), PHP_URL_SCHEME));
    return in_array($scheme, self::WEB_SCHEMES, TRUE);
  }

}
