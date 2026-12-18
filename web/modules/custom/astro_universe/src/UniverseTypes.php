<?php

declare(strict_types=1);

namespace Drupal\astro_universe;

/**
 * Канонические ключи и подписи фильтров карты вселенной.
 *
 * Типы точек хранятся в таксономии universe_type. Для ссылок-фильтров
 * (?type=location и т.д.) и data-type на карте/карточках нужны стабильные
 * латинские ключи, поэтому термин сопоставляется по названию, а при
 * нестандартном названии - по tid из стартовой раскладки таксономии
 * (location=1, hero=2, technology=3, science=4). Всё, что не удалось
 * сопоставить, получает ключ term-{tid} и отдельный чип.
 */
final class UniverseTypes {

  /**
   * Ключ фильтра «Все точки».
   */
  public const ALL_KEY = 'all';

  /**
   * Подпись фильтра «Все точки».
   */
  public const ALL_LABEL = 'Все точки';

  /**
   * Канонические фильтры в порядке вывода: ключ => подпись чипа.
   *
   * Подписи фиксированные, как в макете: фильтр «Локации», а тег у самой
   * точки берётся из названия термина («Локация»).
   */
  public const CANONICAL = [
    'location' => 'Локации',
    'hero' => 'Герои',
    'technology' => 'Технологии',
    'science' => 'Наука',
  ];

  /**
   * Стартовое соответствие tid => ключ фильтра (см. stage4_data.json).
   */
  private const TID_KEYS = [
    1 => 'location',
    2 => 'hero',
    3 => 'technology',
    4 => 'science',
  ];

  /**
   * Возвращает канонический ключ фильтра для термина или NULL.
   *
   * @param int $tid
   *   Идентификатор термина таксономии universe_type.
   * @param string $name
   *   Название термина.
   *
   * @return string|null
   *   Один из ключей CANONICAL либо NULL для нестандартного термина.
   */
  public static function keyForTerm(int $tid, string $name): ?string {
    $normalized = mb_strtolower(trim($name));
    $normalized = strtr($normalized, ['ё' => 'е']);

    if ($normalized !== '') {
      if (
        str_contains($normalized, 'локац') ||
        str_contains($normalized, 'locat') ||
        str_contains($normalized, 'мест')
      ) {
        return 'location';
      }
      if (
        str_contains($normalized, 'геро') ||
        str_contains($normalized, 'hero') ||
        str_contains($normalized, 'персонаж')
      ) {
        return 'hero';
      }
      if (
        str_contains($normalized, 'технолог') ||
        str_contains($normalized, 'technolog')
      ) {
        return 'technology';
      }
      if (
        str_contains($normalized, 'наук') ||
        str_contains($normalized, 'science')
      ) {
        return 'science';
      }
    }

    return self::TID_KEYS[$tid] ?? NULL;
  }

  /**
   * Возвращает ключ фильтра для термина: канонический или term-{tid}.
   *
   * @param int $tid
   *   Идентификатор термина.
   * @param string $name
   *   Название термина.
   *
   * @return string
   *   Ключ фильтра.
   */
  public static function filterKeyForTerm(int $tid, string $name): string {
    return self::keyForTerm($tid, $name) ?? ('term-' . $tid);
  }

}
