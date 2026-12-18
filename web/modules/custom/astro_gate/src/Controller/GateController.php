<?php

namespace Drupal\astro_gate\Controller;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Обрабатывает ввод пароля заглушки и ставит cookie.
 */
class GateController extends ControllerBase {

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('config.factory')
    );
  }

  /**
   * Constructs the controller.
   */
  public function __construct(ConfigFactoryInterface $config_factory) {
    $this->configFactory = $config_factory;
  }

  /**
   * Проверяет пароль и, при успехе, ставит cookie и редиректит.
   */
  public function enter(Request $request): Response {
    $pass = (string) $request->request->get('pass', '');
    $hash = $this->getPassHash();

    // Сравниваем пароль по хешу.
    $valid = !empty($pass) && !empty($hash) && hash_equals($hash, $this->hashPass($pass));

    if ($valid) {
      $timestamp = (string) time();
      $token = $timestamp . '.' . $this->signTimestamp($timestamp);

      $lifetime = (int) $this->configFactory->get('astro_gate.settings')->get('cookie_lifetime');

      $response = new RedirectResponse('/');
      $response->headers->setCookie(
        Cookie::create('astro_gate', $token)
          ->withExpires(time() + $lifetime)
          ->withPath('/')
          ->withHttpOnly(TRUE)
          ->withSecure(TRUE)
          ->withSameSite('Lax')
      );
      return $response;
    }

    // Неверный пароль — обратно на заглушку, к форме внизу.
    return new RedirectResponse('/?need_access=1#gate-access');
  }

  /**
   * Возвращает хеш пароля из settings.php или конфига.
   */
  protected function getPassHash(): string {
    $settings = \Drupal::service('settings');
    $hash = (string) $settings->get('astro_gate_hash', '');
    if (!empty($hash)) {
      return $hash;
    }
    return (string) $this->configFactory->get('astro_gate.settings')->get('pass_hash');
  }

  /**
   * Хеширует пароль для сравнения.
   */
  protected function hashPass(string $pass): string {
    return hash('sha256', $pass);
  }

  /**
   * Подписывает таймстамп HMAC на основе пароля.
   */
  protected function signTimestamp(string $timestamp): string {
    $hash = $this->getPassHash();
    return hash_hmac('sha256', $timestamp, $hash ?: '__astro_gate__');
  }

}
