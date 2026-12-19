<?php

declare(strict_types=1);

/**
 * @file
 * Общие функции статической заглушки астровитянка.рф.
 *
 * Пароль и его хеш хранятся вне Git: хеш читается из settings.local.php
 * Drupal (ключ astro_gate_hash) либо из переменной окружения ASTRO_GATE_HASH.
 * Формат cookie совместим с прежней заглушкой: "<timestamp>.<hmac_sha256>".
 */

const ASTRO_GATE_COOKIE = 'astro_gate';
const ASTRO_GATE_LIFETIME = 2592000;

/**
 * Возвращает SHA256-хеш пароля заглушки.
 */
function astro_gate_get_hash(): string {
  static $hash = NULL;
  if ($hash !== NULL) {
    return $hash;
  }

  $hash = '';
  $env = getenv('ASTRO_GATE_HASH');
  if (is_string($env) && $env !== '') {
    $hash = $env;
    return $hash;
  }

  $settings_file = getenv('ASTRO_GATE_SETTINGS') ?: '/var/www/astro/web/sites/default/settings.local.php';
  if (is_file($settings_file)) {
    $settings = [];
    try {
      // settings.local.php только присваивает значения в $settings.
      include $settings_file;
      if (!empty($settings['astro_gate_hash']) && is_string($settings['astro_gate_hash'])) {
        $hash = $settings['astro_gate_hash'];
      }
    }
    catch (\Throwable $e) {
      $hash = '';
    }
  }

  return $hash;
}

/**
 * Подписывает timestamp.
 */
function astro_gate_sign(string $timestamp, string $hash): string {
  return hash_hmac('sha256', $timestamp, $hash);
}

/**
 * Создаёт значение cookie для текущего момента.
 */
function astro_gate_token(string $hash): string {
  $timestamp = (string) time();
  return $timestamp . '.' . astro_gate_sign($timestamp, $hash);
}

/**
 * Проверяет подпись и срок действия cookie.
 */
function astro_gate_verify(?string $token, string $hash): bool {
  if ($token === NULL || $token === '' || $hash === '') {
    return FALSE;
  }
  $parts = explode('.', $token, 2);
  if (count($parts) !== 2) {
    return FALSE;
  }
  [$timestamp, $signature] = $parts;
  if (!ctype_digit($timestamp)) {
    return FALSE;
  }
  if (!hash_equals(astro_gate_sign($timestamp, $hash), $signature)) {
    return FALSE;
  }
  if (ASTRO_GATE_LIFETIME > 0 && (time() - (int) $timestamp) > ASTRO_GATE_LIFETIME) {
    return FALSE;
  }
  return TRUE;
}

/**
 * Отправляет cookie доступа.
 */
function astro_gate_set_cookie(string $token): void {
  setcookie(ASTRO_GATE_COOKIE, $token, [
    'expires' => time() + ASTRO_GATE_LIFETIME,
    'path' => '/',
    'secure' => TRUE,
    'httponly' => TRUE,
    'samesite' => 'Lax',
  ]);
}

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
