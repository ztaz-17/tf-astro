<?php

declare(strict_types=1);

namespace Drupal\astro_events;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * Формирует iCalendar-файл (RFC 5545) для события.
 *
 * Класс не зависит от Drupal API: принимает готовые данные и возвращает
 * строку ICS. Это позволяет проверять разбор даты, очистку описания,
 * экранирование и перенос строк без поднятого Drupal.
 */
final class IcsFormatter {

  /**
   * Перевод строки по RFC 5545.
   */
  private const CRLF = "\r\n";

  /**
   * Максимальная длина строки ICS в октетах (без учёта CRLF).
   */
  private const MAX_LINE_OCTETS = 75;

  /**
   * Собирает ICS для одного события.
   *
   * @param string $title
   *   Заголовок события (SUMMARY).
   * @param string $descriptionHtml
   *   Описание события, допускается HTML (DESCRIPTION).
   * @param string $location
   *   Место или формат онлайн (LOCATION).
   * @param \DateTimeInterface $start
   *   Момент начала события; в ICS выводится в UTC.
   * @param string $url
   *   Абсолютная ссылка на событие (URL).
   * @param string $uid
   *   Уникальный идентификатор события (UID).
   * @param int $timestamp
   *   Время создания файла (DTSTAMP), Unix timestamp.
   *
   * @return string
   *   Содержимое файла .ics: строки через CRLF, длинные строки перенесены.
   */
  public function build(
    string $title,
    string $descriptionHtml,
    string $location,
    DateTimeInterface $start,
    string $url,
    string $uid,
    int $timestamp,
  ): string {
    $lines = [
      'BEGIN:VCALENDAR',
      'VERSION:2.0',
      'PRODID:-//Astrovityanka//Events//RU',
      'CALSCALE:GREGORIAN',
      'METHOD:PUBLISH',
      'BEGIN:VEVENT',
      'UID:' . self::escapeText($uid),
      'DTSTAMP:' . gmdate('Ymd\THis\Z', $timestamp),
      'DTSTART:' . self::formatUtc($start),
      'SUMMARY:' . self::escapeText($title),
    ];

    $description = self::plainText($descriptionHtml);
    if ($description !== '') {
      $lines[] = 'DESCRIPTION:' . self::escapeText($description);
    }

    $location = self::cleanLine($location);
    if ($location !== '') {
      $lines[] = 'LOCATION:' . self::escapeText($location);
    }

    // URL - значение типа URI: не экранируем ";" и "," как TEXT, но убираем
    // переводы строк, чтобы нельзя было подменить структуру файла.
    $url = trim(preg_replace('/[\r\n]+/', '', $url) ?? $url);
    if ($url !== '') {
      $lines[] = 'URL:' . $url;
    }

    $lines[] = 'END:VEVENT';
    $lines[] = 'END:VCALENDAR';

    return implode(self::CRLF, array_map([self::class, 'fold'], $lines)) . self::CRLF;
  }

  /**
   * Разбирает значение поля field_datetime.
   *
   * Drupal хранит datetime-поля в UTC (DateTimeItemInterface::STORAGE_TIMEZONE)
   * в формате "Y-m-d\TH:i:s". Возвращаем момент в UTC; если значение пустое,
   * некорректное или из будущего формата не разбирается - NULL.
   *
   * @param string $value
   *   Сырое значение поля из БД.
   *
   * @return \DateTimeImmutable|null
   *   Дата начала в UTC или NULL.
   */
  public static function parseStoredDate(string $value): ?DateTimeImmutable {
    $value = trim($value);
    if ($value === '') {
      return NULL;
    }

    $utc = new DateTimeZone('UTC');
    // Штатный формат datetime-поля и близкие варианты: старые данные или
    // значения, записанные вручную, могут не содержать секунды/разделитель T.
    $formats = [
      'Y-m-d\TH:i:s',
      'Y-m-d H:i:s',
      'Y-m-d\TH:i',
      'Y-m-d H:i',
    ];
    foreach ($formats as $format) {
      $date = DateTimeImmutable::createFromFormat('!' . $format, $value, $utc);
      $errors = DateTimeImmutable::getLastErrors();
      $hasErrors = is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0);
      if ($date instanceof DateTimeImmutable && !$hasErrors) {
        return $date->setTimezone($utc);
      }
    }

    // Значение с явным смещением (например, "+03:00") тоже разберём, но
    // сначала проверим, что дата существует: конструктор PHP молча
    // переносит 30 февраля на март.
    $parsed = date_parse($value);
    if (
      !is_array($parsed)
      || ($parsed['error_count'] ?? 0) > 0
      || ($parsed['warning_count'] ?? 0) > 0
      || ($parsed['year'] ?? FALSE) === FALSE
      || ($parsed['month'] ?? FALSE) === FALSE
      || ($parsed['day'] ?? FALSE) === FALSE
    ) {
      return NULL;
    }

    try {
      return (new DateTimeImmutable($value, $utc))->setTimezone($utc);
    }
    catch (\Exception) {
      return NULL;
    }
  }

  /**
   * Форматирует момент по RFC 5545: UTC и суффикс Z.
   */
  public static function formatUtc(DateTimeInterface $date): string {
    $utc = DateTimeImmutable::createFromInterface($date)->setTimezone(new DateTimeZone('UTC'));
    return $utc->format('Ymd\THis\Z');
  }

  /**
   * Строит UID события: стабилен для узла и домена сайта.
   */
  public static function uid(int $nid, string $url, string $fallbackHost = 'astrovityanka'): string {
    $host = parse_url($url, PHP_URL_HOST);
    if (!is_string($host) || $host === '') {
      $host = $fallbackHost;
    }
    return 'event-' . $nid . '@' . $host;
  }

  /**
   * Экранирует значение TEXT по RFC 5545: "\", ";", ",", перевод строки.
   */
  public static function escapeText(string $text): string {
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    // Управляющие символы, кроме перевода строки и табуляции, в TEXT
    // недопустимы.
    $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? $text;

    return str_replace(
      ['\\', ';', ',', "\n"],
      ['\\\\', '\\;', '\\,', '\\n'],
      $text,
    );
  }

  /**
   * Превращает HTML описания в аккуратный простой текст.
   *
   * Скрипты и стили выкидываются вместе с содержимым, блочные теги дают
   * переносы строк, пункты списков - "- ". Сущности раскрываются, пробелы
   * схлопываются, пустые строки убираются.
   */
  public static function plainText(string $html): string {
    $html = trim($html);
    if ($html === '') {
      return '';
    }

    $text = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $html) ?? $html;
    $text = preg_replace('#<!--.*?-->#s', ' ', $text) ?? $text;
    $text = preg_replace('#<br\s*/?>#i', "\n", $text) ?? $text;
    $text = preg_replace('#<li\b[^>]*>#i', '- ', $text) ?? $text;
    $text = preg_replace(
      '#</(p|div|li|h[1-6]|blockquote|tr|table|ul|ol|section|article|figure|figcaption|pre|dt|dd)>#i',
      "\n",
      $text,
    ) ?? $text;
    $text = strip_tags($text);
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = str_replace(["\xC2\xA0", "\r\n", "\r"], [' ', "\n", "\n"], $text);

    $lines = preg_split('/\n/', $text) ?: [];
    $clean = [];
    foreach ($lines as $line) {
      $line = trim(preg_replace('/[ \t]+/u', ' ', $line) ?? $line);
      if ($line !== '') {
        $clean[] = $line;
      }
    }

    return implode("\n", $clean);
  }

  /**
   * Переносит длинную строку ICS по 75 октетов (RFC 5545, 3.1).
   *
   * Строка продолжения начинается с пробела, поэтому в неё влезает 74 октета.
   * Символы UTF-8 не разрезаются.
   */
  public static function fold(string $line): string {
    $line = str_replace(["\r", "\n"], '', $line);
    if (strlen($line) <= self::MAX_LINE_OCTETS) {
      return $line;
    }

    $characters = preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY);
    if ($characters === FALSE) {
      // Невалидный UTF-8: режем по байтам, чтобы файл остался разбираемым.
      return implode(self::CRLF . ' ', str_split($line, self::MAX_LINE_OCTETS - 1));
    }

    $result = '';
    $current = '';
    $limit = self::MAX_LINE_OCTETS;
    foreach ($characters as $character) {
      $length = strlen($character);
      if ($current !== '' && strlen($current) + $length > $limit) {
        $result .= ($result === '' ? '' : self::CRLF . ' ') . $current;
        $current = '';
        // На строке продолжения первый октет занимает пробел.
        $limit = self::MAX_LINE_OCTETS - 1;
      }
      $current .= $character;
    }
    if ($current !== '') {
      $result .= ($result === '' ? '' : self::CRLF . ' ') . $current;
    }

    return $result;
  }

  /**
   * Убирает переводы строк и схлопывает пробелы в однострочном поле.
   */
  private static function cleanLine(string $value): string {
    $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
    return trim($value);
  }

}
