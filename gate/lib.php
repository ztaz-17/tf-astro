<?php

declare(strict_types=1);

/**
 * @file
 * Общие функции статической заглушки астровитянка.рф.
 *
 * Заглушка открытая: пароля и проверки cookie больше нет. Настройки лежат
 * в gate/settings.php; дату запуска можно переопределить переменной окружения
 * ASTRO_GATE_LAUNCH_AT (удобно для проверок).
 */

const ASTRO_GATE_DEFAULT_LAUNCH_AT = '2027-01-09T12:00:00+03:00';

/**
 * Читает gate/settings.php.
 */
function astro_gate_get_settings(): array {
  static $settings = NULL;
  if ($settings !== NULL) {
    return $settings;
  }

  $settings = [];
  $file = __DIR__ . '/settings.php';
  if (is_file($file)) {
    try {
      $loaded = include $file;
      if (is_array($loaded)) {
        $settings = $loaded;
      }
    }
    catch (\Throwable $e) {
      $settings = [];
    }
  }
  return $settings;
}

/**
 * Дата запуска в виде строки ISO 8601.
 */
function astro_gate_get_launch_at(): string {
  $env = getenv('ASTRO_GATE_LAUNCH_AT');
  if (is_string($env) && trim($env) !== '') {
    return trim($env);
  }
  $settings = astro_gate_get_settings();
  $value = trim((string) ($settings['launch_at'] ?? ''));
  return $value !== '' ? $value : ASTRO_GATE_DEFAULT_LAUNCH_AT;
}

/**
 * Дата запуска как Unix timestamp.
 */
function astro_gate_get_launch_timestamp(): int {
  $value = astro_gate_get_launch_at();
  $timestamp = strtotime($value);
  if ($timestamp === FALSE) {
    $timestamp = strtotime(ASTRO_GATE_DEFAULT_LAUNCH_AT);
  }
  return $timestamp !== FALSE ? $timestamp : 0;
}
