<?php

namespace Drupal\astro_gate\EventSubscriber;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\PageCache\ResponsePolicy\KillSwitch;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\SessionManagerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\ViewEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Закрывает весь сайт заглушкой, пока нет валидной gate-cookie или сессии.
 */
class AstroGateSubscriber implements EventSubscriberInterface {

  /**
   * Имя cookie.
   */
  const COOKIE_NAME = 'astro_gate';

  /**
   * The current user.
   *
   * @var \Drupal\Core\Session\AccountInterface
   */
  protected $currentUser;

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * The page cache kill switch.
   *
   * @var \Drupal\Core\PageCache\ResponsePolicy\KillSwitch
   */
  protected $killSwitch;

  /**
   * Constructs the subscriber.
   */
  public function __construct(AccountInterface $current_user, ConfigFactoryInterface $config_factory, KillSwitch $kill_switch) {
    $this->currentUser = $current_user;
    $this->configFactory = $config_factory;
    $this->killSwitch = $kill_switch;
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // VIEW: правильное место для подмены ответа контроллера в Drupal 8+.
    // setResponse на REQUEST перезаписывается view-слушателями; на VIEW ответ
    // уже финальный для main request, и мы заменяем его заглушкой.
    $events[KernelEvents::VIEW][] = ['onView', 300];
    return $events;
  }

  /**
   * Перекрывает весь сайт заглушкой, если нет валидной cookie/сессии.
   */
  public function onView(ViewEvent $event): void {
    $config = $this->configFactory->get('astro_gate.settings');
    if (!$config->get('enabled')) {
      return;
    }
    if ($this->currentUser->isAuthenticated()) {
      return;
    }
    $request = $event->getRequest();
    $path = $request->getPathInfo();
    if ($this->isExcludedPath($path)) {
      return;
    }
    if ($this->hasValidCookie($request->cookies->get(self::COOKIE_NAME))) {
      return;
    }

    $this->killSwitch->trigger();
    $error = $request->query->has('need_access');
    $response = new Response($this->renderGatePage($error), Response::HTTP_OK, [
      'Content-Type' => 'text/html; charset=utf-8',
    ]);
    $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    $event->setResponse($response);
    $event->stopPropagation();
  }

  /**
   * Проверяет, что cookie подписана корректным HMAC.
   */
  protected function hasValidCookie(?string $value): bool {
    if (empty($value)) {
      return FALSE;
    }
    // Формат: таймстамп.hmac
    $parts = explode('.', $value, 2);
    if (count($parts) !== 2) {
      return FALSE;
    }
    [$timestamp, $hmac] = $parts;

    // Проверка срока.
    $lifetime = (int) $this->configFactory->get('astro_gate.settings')->get('cookie_lifetime');
    if ($lifetime > 0 && (time() - (int) $timestamp) > $lifetime) {
      return FALSE;
    }

    $expected = $this->signToken($timestamp);
    return hash_equals($expected, $hmac);
  }

  /**
   * Формирует HMAC для таймстампа на основе пароля.
   */
  protected function signToken(string $timestamp): string {
    $hash = $this->getPassHash();
    return hash_hmac('sha256', $timestamp, $hash ?: '__astro_gate__');
  }

  /**
   * Возвращает хеш пароля из settings.php или конфига.
   */
  protected function getPassHash(): string {
    $settings = \Drupal::hasContainer() ? \Drupal::service('settings') : NULL;
    $hash = $settings ? (string) $settings->get('astro_gate_hash', '') : '';
    if (!empty($hash)) {
      return $hash;
    }
    return (string) $this->configFactory->get('astro_gate.settings')->get('pass_hash');
  }

  /**
   * Проверяет, относится ли путь к исключённым.
   */
  protected function isExcludedPath(string $path): bool {
    $excluded = [
      '/astro-gate/enter',
      '/system/ajax',
      '/batch',
      '/update.php',
      '/install.php',
      '/core/install.php',
      '/cron',
    ];
    foreach ($excluded as $prefix) {
      if (str_starts_with($path, $prefix)) {
        return TRUE;
      }
    }
    // Статические ресурсы (тема, файлы, JS/CSS) не трогаем.
    if (preg_match('#\.(css|js|png|jpg|jpeg|gif|svg|webp|ico|woff2?|map|txt)$#i', $path)) {
      return TRUE;
    }
    return FALSE;
  }

  /**
   * Рендерит HTML заглушки.
   */
  protected function renderGatePage(bool $show_error = FALSE): string {
    $config = $this->configFactory->get('astro_gate.settings');
    $message = (string) $config->get('message');

    // Экранирование текста для вставки в HTML.
    $message_safe = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
    $error_html = $show_error
      ? '<div class="gate-error" id="gate-error" role="alert">Неверный пароль. Попробуйте ещё раз.</div>'
      : '';
    $invalid_attr = $show_error ? ' aria-invalid="true"' : '';

    return <<<HTML
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="theme-color" content="#06142f">
<title>Астровитянка — скоро запуск</title>
<style>
@font-face{font-family:'Unbounded';font-style:normal;font-weight:400 700;font-display:swap;src:url('/modules/custom/astro_gate/assets/fonts/Yq6W-LOTXCb04q32xlpwv8ZfrxE.woff2') format('woff2');unicode-range:U+0301,U+0400-045F,U+0490-0491,U+04B0-04B1,U+2116;}
@font-face{font-family:'Unbounded';font-style:normal;font-weight:400 700;font-display:swap;src:url('/modules/custom/astro_gate/assets/fonts/Yq6W-LOTXCb04q32xlpwu8Zf.woff2') format('woff2');unicode-range:U+0000-00FF,U+0131,U+0152-0153,U+02BB-02BC,U+02C6,U+02DA,U+02DC,U+0304,U+0308,U+0329,U+2000-206F,U+20AC,U+2122,U+2191,U+2193,U+2212,U+2215,U+FEFF,U+FFFD;}
@font-face{font-family:'Golos Text';font-style:normal;font-weight:400 700;font-display:swap;src:url('/modules/custom/astro_gate/assets/fonts/q5uCsoe9Lv5t7Meb31EcExd8hLxR.woff2') format('woff2');unicode-range:U+0301,U+0400-045F,U+0490-0491,U+04B0-04B1,U+2116;}
@font-face{font-family:'Golos Text';font-style:normal;font-weight:400 700;font-display:swap;src:url('/modules/custom/astro_gate/assets/fonts/q5uCsoe9Lv5t7Meb31EcExN8hA.woff2') format('woff2');unicode-range:U+0000-00FF,U+0131,U+0152-0153,U+02BB-02BC,U+02C6,U+02DA,U+02DC,U+0304,U+0308,U+0329,U+2000-206F,U+20AC,U+2122,U+2191,U+2193,U+2212,U+2215,U+2215,U+FEFF,U+FFFD;}
:root{--ast-space:#06142f;--ast-space-deep:#050f23;--ast-ink:#0a2350;--ast-ink-mid:#10356f;--ast-ink-light:#224a89;--ast-blue:#2f6bff;--ast-blue-wash:#6a9aff;--ast-blue-deep:#2455d8;--ast-ice:#dbe9ff;--ast-paper:#f4f8ff;--ast-white:#fff;--ast-gold:#f5c451;--ast-coral:#ff7f6e;--ast-text-bright:#fff;--ast-text-soft:#d7e8ff;--ast-text-body:#a9bfdf;--ast-text-dim:#879fc4;--ast-text-faint:#7e97be;--ast-line:rgba(219,233,255,.14);--ast-line-soft:rgba(219,233,255,.08);--ast-focus:#dbe9ff;--ast-display:'Unbounded','Bahnschrift','Golos Text',sans-serif;--ast-text:'Golos Text','Segoe UI',Arial,sans-serif;--ast-ease:cubic-bezier(.22,1,.36,1)}
*,*::before,*::after{box-sizing:border-box}
html{height:100%;color-scheme:dark}
@media (prefers-reduced-motion:no-preference){html{scroll-behavior:smooth}}
body{margin:0;min-height:100%;background:var(--ast-space);color:var(--ast-white);font-family:var(--ast-text);font-size:16px;line-height:1.5;-webkit-font-smoothing:antialiased;text-rendering:optimizeLegibility}
img{display:block;max-width:100%;height:auto}
a{color:inherit}
button,input{font:inherit}
::selection{background:var(--ast-blue);color:#fff}
.gate{position:relative;isolation:isolate;min-height:100vh;min-height:100svh;overflow:hidden;background:radial-gradient(120% 90% at 82% 4%, rgba(47,107,255,.20) 0%, rgba(6,20,47,0) 56%),radial-gradient(95% 85% at 8% 100%, rgba(10,35,80,.95) 0%, rgba(6,20,47,0) 62%),linear-gradient(155deg, #06142f 0%, #071a3c 46%, #050f23 100%)}
.gate-bg{position:absolute;inset:0;z-index:0;pointer-events:none;overflow:hidden}
.gate-bg::before{content:"";position:absolute;right:-8%;top:-18%;width:78vw;height:78vw;max-width:980px;max-height:980px;border-radius:50%;background:radial-gradient(circle at 50% 50%, rgba(47,107,255,.26) 0%, rgba(47,107,255,.09) 36%, transparent 68%);filter:blur(8px)}
.gate-grid{position:absolute;inset:0;background-image:linear-gradient(rgba(219,233,255,.055) 1px, transparent 1px),linear-gradient(90deg, rgba(219,233,255,.055) 1px, transparent 1px);background-size:72px 72px;-webkit-mask-image:radial-gradient(ellipse 82% 74% at 68% 44%, #000 0%, transparent 76%);mask-image:radial-gradient(ellipse 82% 74% at 68% 44%, #000 0%, transparent 76%)}
.gate-sky{position:absolute;inset:0;width:100%;height:100%;opacity:.95}
.gate-noise{position:absolute;inset:0;opacity:.055;mix-blend-mode:soft-light;background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='180' height='180'%3E%3Cfilter id='n'%3E%3CfeTurbulence type='fractalNoise' baseFrequency='.85' numOctaves='2' stitchTiles='stitch'/%3E%3C/filter%3E%3Crect width='100%25' height='100%25' filter='url(%23n)'/%3E%3C/svg%3E");background-size:180px 180px}
.gate-vignette{position:absolute;inset:0;background:linear-gradient(90deg, rgba(5,15,35,.78) 0%, rgba(5,15,35,.34) 34%, rgba(5,15,35,0) 62%),radial-gradient(125% 105% at 50% 38%, transparent 42%, rgba(2,8,20,.58) 100%)}
.gate-shell{position:relative;z-index:2;display:flex;flex-direction:column;width:100%;max-width:1352px;margin:0 auto;min-height:100vh;min-height:100svh;padding:clamp(18px,2.2vw,28px) clamp(20px,4vw,56px) clamp(16px,2vw,24px)}
.gate-top{display:flex;align-items:center;justify-content:space-between;gap:16px;flex:none}
.gate-brand{display:inline-flex;align-items:center;gap:10px;font-family:var(--ast-display);font-weight:600;font-size:clamp(11px,.95vw,13px);letter-spacing:.06em;text-transform:uppercase;color:var(--ast-text-bright);white-space:nowrap}
.gate-brand svg{width:clamp(24px,2.2vw,30px);height:auto;color:var(--ast-ice);flex:none}
.gate-status{display:inline-flex;align-items:center;gap:8px;padding:8px 12px;border-radius:999px;border:1px solid rgba(245,196,81,.28);background:rgba(245,196,81,.06);font-size:10px;line-height:1;font-weight:600;letter-spacing:.14em;text-transform:uppercase;color:var(--ast-gold);white-space:nowrap}
.gate-status i{display:block;width:6px;height:6px;border-radius:50%;background:var(--ast-gold);box-shadow:0 0 12px rgba(245,196,81,.9);flex:none}
.gate-main{flex:1 1 auto;display:flex;align-items:flex-start;padding:clamp(26px,5vh,48px) 0 clamp(18px,3vh,32px)}
.gate-hero{display:flex;flex-direction:column;width:100%;min-width:0}
.gate-copy{position:relative;z-index:3;max-width:760px}
.gate-eyebrow{display:inline-flex;align-items:center;gap:10px;flex-wrap:wrap;margin:0 0 clamp(14px,2.2vh,22px);font-size:clamp(9.5px,.78vw,11px);line-height:1.5;font-weight:600;letter-spacing:.16em;text-transform:uppercase;color:#a9c7ff}
.gate-eyebrow .dot{width:7px;height:7px;border-radius:50%;background:var(--ast-gold);box-shadow:0 0 12px rgba(245,196,81,.9);flex:none}
.gate-title{margin:0 0 clamp(10px,1.6vh,16px);font-family:var(--ast-display);font-weight:600;font-size:clamp(36px,5.75vw,82px);line-height:.9;letter-spacing:-.06em;color:var(--ast-text-bright);white-space:nowrap;text-shadow:0 0 70px rgba(47,107,255,.22)}
.gate-slogan{margin:0 0 clamp(10px,1.6vh,14px);font-family:var(--ast-text);font-weight:500;font-size:clamp(18px,2.2vw,30px);line-height:1.22;letter-spacing:-.012em;color:var(--ast-text-soft);text-wrap:balance}
.gate-lead{margin:0;max-width:46ch;font-size:clamp(15px,1.1vw,16px);line-height:1.62;color:var(--ast-text-body);text-wrap:balance}
.gate-jump{display:inline-flex;align-items:center;gap:8px;min-height:44px;margin-top:clamp(6px,1.4vh,14px);font-size:12px;font-weight:500;line-height:1;letter-spacing:.01em;color:var(--ast-text-dim);text-decoration:none;transition:color .2s ease}
.gate-jump .gate-jump-label{border-bottom:1px dashed rgba(219,233,255,.28);padding-bottom:3px;transition:border-color .2s ease}
.gate-jump .gate-jump-arrow{display:inline-block;transition:transform .2s ease}
.gate-jump:hover{color:#fff}
.gate-jump:hover .gate-jump-label{border-color:rgba(255,255,255,.6)}
.gate-jump:hover .gate-jump-arrow{transform:translateY(2px)}
.gate-jump:focus-visible{outline:2px solid var(--ast-focus);outline-offset:4px;border-radius:4px}
.gate-books{position:relative;isolation:isolate;display:flex;justify-content:flex-end;align-items:center;margin-top:clamp(8px,1.6vh,16px);padding:clamp(22px,4vw,42px) 0 clamp(24px,4vw,44px)}
.gate-books::before{content:"";position:absolute;z-index:0;pointer-events:none;right:clamp(-110px,-5vw,-20px);top:50%;transform:translateY(-50%);width:clamp(270px,31vw,470px);aspect-ratio:1;border-radius:50%;background:radial-gradient(circle at 34% 30%, #a9c7ff 0%, #4c82ff 24%, #2f6bff 46%, #0a2350 78%);opacity:.86;box-shadow:0 0 130px rgba(47,107,255,.38), inset -34px -46px 90px rgba(5,15,35,.62)}
.gate-books::after{content:"";position:absolute;z-index:1;pointer-events:none;left:50%;top:50%;transform:translate(-50%,-50%) rotate(-18deg);width:min(142%,680px);aspect-ratio:2.55/1;border-radius:50%;border:1px solid rgba(219,233,255,.18)}
.gate-book-slot{position:relative;flex:none;animation:gate-float 11s ease-in-out infinite alternate}
.gate-book-slot--1{z-index:2;width:clamp(170px,21vw,300px);transform:rotate(-7deg) translateY(4px)}
.gate-book-slot--2{z-index:3;width:clamp(150px,18.5vw,264px);margin-left:clamp(-70px,-5vw,-26px);transform:rotate(5deg) translateY(34px)}
.gate-book{width:100%;border-radius:3px;filter:drop-shadow(0 26px 40px rgba(2,8,20,.72)) drop-shadow(0 0 36px rgba(106,154,255,.22))}
.gate-foot{position:relative;z-index:3;flex:none;margin-top:clamp(8px,1.6vh,18px);padding-top:clamp(16px,2.2vh,22px);border-top:1px solid var(--ast-line)}
.gate-foot-main{display:flex;flex-direction:column;gap:14px}
.gate-foot-text{min-width:0}
.gate-note{margin:0;font-size:13px;line-height:1.5;color:var(--ast-text-body)}
.gate-hint{margin:4px 0 0;font-size:12px;line-height:1.45;color:var(--ast-text-faint)}
.gate-form{display:flex;flex-direction:column;gap:6px;width:100%;scroll-margin-top:24px}
.gate-label{font-size:10px;line-height:1;font-weight:600;letter-spacing:.15em;text-transform:uppercase;color:#8fa9d0}
.gate-row{display:flex;align-items:stretch;gap:8px;width:100%}
.gate-input{flex:1 1 auto;min-width:0;height:44px;padding:0 16px;border-radius:999px;border:1px solid rgba(219,233,255,.18);background:rgba(6,20,47,.55);color:#fff;font-size:16px;line-height:1;letter-spacing:.02em;caret-color:#fff;outline:none;transition:border-color .2s ease, box-shadow .2s ease, background .2s ease}
.gate-input::placeholder{color:var(--ast-text-faint);opacity:.95;letter-spacing:0}
.gate-input:hover{border-color:rgba(219,233,255,.34)}
.gate-input:focus{border-color:var(--ast-blue);background:rgba(6,20,47,.74);box-shadow:0 0 0 3px rgba(47,107,255,.28)}
.gate-input[aria-invalid="true"]{border-color:var(--ast-coral);box-shadow:0 0 0 3px rgba(255,127,110,.18)}
.gate-input:-webkit-autofill{-webkit-text-fill-color:#fff;-webkit-box-shadow:0 0 0 1000px #0a1f42 inset;transition:background-color 9999s ease-out}
.gate-submit{flex:none;display:inline-flex;align-items:center;justify-content:center;gap:8px;height:44px;padding:0 18px;border-radius:999px;cursor:pointer;border:1px solid rgba(106,154,255,.45);background:rgba(47,107,255,.12);color:var(--ast-ice);font-family:var(--ast-text);font-size:13px;font-weight:600;line-height:1;transition:background .2s ease, border-color .2s ease, color .2s ease, transform .15s ease}
.gate-submit .gate-submit-arrow{font-size:14px;line-height:1;transition:transform .2s ease}
.gate-submit:hover{background:var(--ast-blue);border-color:var(--ast-blue);color:#fff}
.gate-submit:hover .gate-submit-arrow{transform:translateX(2px)}
.gate-submit:active{background:var(--ast-blue-deep);border-color:var(--ast-blue-deep);transform:translateY(1px)}
.gate-submit:focus-visible{outline:2px solid var(--ast-focus);outline-offset:3px}
.gate-error{margin:4px 0 0;padding-left:10px;border-left:2px solid var(--ast-coral);font-size:12px;line-height:1.4;color:var(--ast-coral)}
.gate-meta{display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap;margin-top:14px;padding-top:12px;border-top:1px solid var(--ast-line-soft);font-size:11px;line-height:1.5;color:var(--ast-text-faint)}
.gate-meta .gate-coord{font-size:10px;font-weight:600;letter-spacing:.14em;text-transform:uppercase;white-space:nowrap}
@media (min-width:900px){.gate-hero{display:grid;grid-template-columns:minmax(0,1.2fr) minmax(0,.8fr);align-items:center;gap:clamp(24px,3.6vw,56px)}.gate-copy{max-width:none}.gate-main{align-items:center;padding:clamp(18px,3vh,40px) 0 clamp(14px,2.4vh,28px)}.gate-books{margin-top:0;padding:clamp(26px,3vw,40px) 0 clamp(28px,3vw,44px)}.gate-foot-main{flex-direction:row;align-items:flex-end;justify-content:space-between;gap:32px}.gate-form{width:min(100%,380px);flex:none}.gate-meta{margin-top:16px}}
@media (min-width:1200px){.gate-main{padding:clamp(20px,3.4vh,44px) 0 clamp(16px,2.6vh,30px)}.gate-book-slot--2{transform:rotate(5deg) translateY(42px)}}
@media (max-width:899px){.gate-main{align-items:flex-start;padding:clamp(28px,5vh,44px) 0 0}.gate-books{align-self:stretch}}
@media (max-width:480px){.gate-books{padding-top:18px;padding-bottom:20px}.gate-book-slot--1{transform:rotate(-6deg) translateY(2px)}.gate-book-slot--2{transform:rotate(5deg) translateY(22px);margin-left:-40px}.gate-foot{padding-top:16px}.gate-meta{font-size:10.5px}}
@keyframes gate-rise{from{opacity:0;transform:translateY(16px)}to{opacity:1;transform:translateY(0)}}
@keyframes gate-fade{from{opacity:0}to{opacity:1}}
@keyframes gate-float{from{translate:0 0}to{translate:0 -9px}}
.gate-eyebrow,.gate-title,.gate-slogan,.gate-lead,.gate-jump{animation:gate-rise .8s var(--ast-ease) both}
.gate-eyebrow{animation-delay:.05s}
.gate-title{animation-delay:.12s}
.gate-slogan{animation-delay:.2s}
.gate-lead{animation-delay:.27s}
.gate-jump{animation-delay:.34s}
.gate-books{animation:gate-fade 1.1s .18s ease both}
.gate-top,.gate-foot{animation:gate-fade .9s ease both}
.gate-foot{animation-delay:.3s}
@media (prefers-reduced-motion:reduce){*,*::before,*::after{animation:none!important;transition:none!important}html{scroll-behavior:auto}}
</style>
</head>
<body>
<div class="gate">
  <div class="gate-bg" aria-hidden="true">
    <div class="gate-grid"></div>
    <svg class="gate-sky" viewBox="0 0 1440 900" preserveAspectRatio="xMidYMid slice" focusable="false">
      <g fill="none" stroke="#7fa7ff" stroke-width="1" opacity=".26">
        <path d="M560 160 L650 110 L760 150 L860 95 L930 198"/>
        <path d="M520 700 L650 650 L780 629 L900 690 L980 792"/>
        <path d="M1000 300 L1100 81 L1220 150"/>
      </g>
      <g fill="#dbe9ff">
        <circle cx="560" cy="160" r="2.1" opacity=".7"/><circle cx="760" cy="150" r="1.7" opacity=".55"/><circle cx="860" cy="95" r="1.6" opacity=".5"/><circle cx="520" cy="700" r="1.8" opacity=".55"/><circle cx="650" cy="650" r="1.5" opacity=".5"/><circle cx="900" cy="690" r="1.7" opacity=".55"/><circle cx="1000" cy="300" r="1.8" opacity=".55"/><circle cx="1220" cy="150" r="1.6" opacity=".45"/>
      </g>
      <g fill="none" stroke="#6a9aff" opacity=".15">
        <ellipse cx="1080" cy="450" rx="560" ry="196" transform="rotate(-18 1080 450)"/>
        <ellipse cx="1080" cy="450" rx="430" ry="136" transform="rotate(-18 1080 450)"/>
      </g>
      <g fill="#dbe9ff">
        <circle cx="881.1" cy="51" r="1.1" opacity=".36"/><circle cx="411.2" cy="116.1" r="1.8" opacity=".27"/><circle cx="676.6" cy="55" r="1" opacity=".35"/><circle cx="845.9" cy="501.4" r="1.8" opacity=".45"/><circle cx="702.3" cy="263.7" r=".7" opacity=".64"/><circle cx="430.1" cy="385" r="1.1" opacity=".31"/><circle cx="1179.8" cy="312.7" r=".8" opacity=".43"/><circle cx="617.4" cy="318.9" r="1.1" opacity=".67"/><circle cx="965.9" cy="480.4" r="1.4" opacity=".26"/><circle cx="555.6" cy="558.1" r="1.2" opacity=".54"/><circle cx="942.3" cy="68.5" r="1" opacity=".65"/><circle cx="1206.1" cy="748.5" r=".8" opacity=".43"/><circle cx="706.2" cy="730.7" r=".9" opacity=".43"/><circle cx="476.9" cy="254.3" r=".8" opacity=".56"/><circle cx="440.9" cy="642.5" r=".9" opacity=".48"/><circle cx="533.8" cy="807.3" r="1.8" opacity=".34"/><circle cx="584.8" cy="675.4" r=".7" opacity=".35"/><circle cx="310.2" cy="295" r="1.1" opacity=".26"/><circle cx="1138.3" cy="506.4" r="1.2" opacity=".34"/><circle cx="749.3" cy="773.1" r="1.6" opacity=".3"/><circle cx="411.3" cy="655.8" r="1.8" opacity=".37"/><circle cx="829.5" cy="784.2" r="1.4" opacity=".42"/><circle cx="1217.5" cy="146.2" r="1.6" opacity=".27"/><circle cx="324.3" cy="122.1" r=".9" opacity=".66"/><circle cx="676.8" cy="83.4" r="1.4" opacity=".55"/><circle cx="720" cy="241.2" r="1.8" opacity=".7"/><circle cx="290.8" cy="635.4" r="1.8" opacity=".64"/><circle cx="1002.5" cy="315.7" r="1.1" opacity=".46"/><circle cx="706.5" cy="831.2" r="1.1" opacity=".76"/><circle cx="996.2" cy="456.5" r=".8" opacity=".71"/><circle cx="560.5" cy="566.7" r="1" opacity=".31"/><circle cx="996.8" cy="483.1" r="1.8" opacity=".73"/><circle cx="843" cy="440.4" r=".8" opacity=".74"/><circle cx="1106" cy="728.6" r="1.1" opacity=".35"/><circle cx="506.4" cy="506.6" r=".8" opacity=".27"/><circle cx="736.8" cy="88.1" r="1.8" opacity=".65"/><circle cx="400.7" cy="429.2" r="1.8" opacity=".31"/><circle cx="776" cy="539.5" r="1" opacity=".74"/><circle cx="989.9" cy="609.5" r="1.1" opacity=".44"/><circle cx="911.4" cy="343.7" r="1.8" opacity=".47"/><circle cx="513" cy="83.8" r=".7" opacity=".55"/><circle cx="496.3" cy="215" r=".8" opacity=".62"/><circle cx="335.3" cy="86.6" r=".7" opacity=".7"/><circle cx="346.6" cy="229.9" r="1.6" opacity=".34"/><circle cx="404.4" cy="815.8" r="1.6" opacity=".36"/><circle cx="724.6" cy="371.9" r=".8" opacity=".27"/><circle cx="137.8" cy="385.8" r="1.6" opacity=".7"/><circle cx="43.5" cy="578.9" r=".8" opacity=".25"/><circle cx="212.1" cy="702.5" r=".8" opacity=".36"/><circle cx="77.6" cy="406.8" r="1.4" opacity=".32"/><circle cx="145.7" cy="764.6" r=".8" opacity=".47"/><circle cx="245.3" cy="492.3" r=".7" opacity=".59"/><circle cx="165.1" cy="42.4" r=".8" opacity=".74"/><circle cx="242.2" cy="169.7" r="1.6" opacity=".49"/><circle cx="246.2" cy="788.1" r=".9" opacity=".43"/><circle cx="276.3" cy="252.8" r="1.6" opacity=".38"/><circle cx="204.1" cy="643.6" r="1.8" opacity=".59"/><circle cx="151.7" cy="189.5" r="1" opacity=".76"/><circle cx="174.8" cy="485.4" r="1.2" opacity=".25"/><circle cx="176" cy="452.4" r="1.8" opacity=".31"/><circle cx="270.2" cy="97.3" r=".9" opacity=".26"/><circle cx="47" cy="753.9" r="1.4" opacity=".29"/><circle cx="252.6" cy="236.8" r=".7" opacity=".57"/><circle cx="134.8" cy="520.3" r="1.8" opacity=".4"/>
      </g>
      <g fill="#dbe9ff">
        <path d="M650 110 l2.7 7.3 7.3 2.7 -7.3 2.7 -2.7 7.3 -2.7 -7.3 -7.3 -2.7 7.3 -2.7z" opacity=".9"/><path d="M930 198 l3.24 8.76 8.76 3.24 -8.76 3.24 -3.24 8.76 -3.24 -8.76 -8.76 -3.24 8.76 -3.24z" opacity=".85"/><path d="M1100 81 l2.43 6.57 6.57 2.43 -6.57 2.43 -2.43 6.57 -2.43 -6.57 -6.57 -2.43 6.57 -2.43z" opacity=".7"/><path d="M780 629 l2.97 8.03 8.03 2.97 -8.03 2.97 -2.97 8.03 -2.97 -8.03 -8.03 -2.97 8.03 -2.97z" opacity=".8"/><path d="M560 731.5 l2.295 6.205 6.205 2.295 -6.205 2.295 -2.295 6.205 -2.295 -6.205 -6.205 -2.295 6.205 -2.295z" opacity=".65"/><path d="M1180 612 l2.16 5.84 5.84 2.16 -5.84 2.16 -2.16 5.84 -2.16 -5.84 -5.84 -2.16 5.84 -2.16z" opacity=".55"/><path d="M460 292.5 l2.025 5.475 5.475 2.025 -5.475 2.025 -2.025 5.475 -2.025 -5.475 -5.475 -2.025 5.475 -2.025z" opacity=".55"/><path d="M980 792 l2.16 5.84 5.84 2.16 -5.84 2.16 -2.16 5.84 -2.16 -5.84 -5.84 -2.16 5.84 -2.16z" opacity=".6"/>
      </g>
    </svg>
    <div class="gate-noise"></div>
    <div class="gate-vignette"></div>
  </div>
  <div class="gate-shell">
    <header class="gate-top">
      <div class="gate-brand">
        <svg viewBox="0 0 36 36" aria-hidden="true" focusable="false">
          <circle cx="18" cy="18" r="8.6" fill="currentColor" opacity=".92"/>
          <circle cx="18" cy="18" r="13.6" fill="none" stroke="currentColor" stroke-width="1.4"/>
          <ellipse cx="18" cy="18" rx="17.2" ry="6.2" fill="none" stroke="currentColor" stroke-width="1" transform="rotate(-18 18 18)" opacity=".65"/>
        </svg>
        Астровитянка
      </div>
      <div class="gate-status"><i aria-hidden="true"></i>Скоро запуск</div>
    </header>
    <main class="gate-main">
      <div class="gate-hero">
        <div class="gate-copy">
          <div class="gate-eyebrow"><span class="dot" aria-hidden="true"></span>Ник Горькавый • новое издание</div>
          <h1 class="gate-title">Астровитянка</h1>
          <p class="gate-slogan">Космический Маугли возвращается</p>
          <p class="gate-lead">Новая история о науке, дружбе и выборе. Для тех, кто смотрит на звёзды.</p>
          <a class="gate-jump" href="#gate-access"><span class="gate-jump-label">Вход по паролю</span><span class="gate-jump-arrow" aria-hidden="true">↓</span></a>
        </div>
        <div class="gate-books">
          <div class="gate-book-slot gate-book-slot--1">
            <img class="gate-book" src="/modules/custom/astro_gate/assets/books/book1.webp" width="600" height="744" alt="Обложка книги «Астровитянка. Космический Маугли»" decoding="async" fetchpriority="high">
          </div>
          <div class="gate-book-slot gate-book-slot--2">
            <img class="gate-book" src="/modules/custom/astro_gate/assets/books/book2.webp" width="600" height="744" alt="Обложка книги «Астровитянка. Теория катастрофы»" decoding="async">
          </div>
        </div>
      </div>
    </main>
    <footer class="gate-foot">
      <div class="gate-foot-main">
        <div class="gate-foot-text">
          <p class="gate-note">{$message_safe}</p>
          <p class="gate-hint" id="gate-hint">После входа доступ сохраняется в этом браузере.</p>
        </div>
        <form class="gate-form" id="gate-access" method="post" action="/astro-gate/enter">
          <label class="gate-label" for="gate-pass">Пароль доступа</label>
          <div class="gate-row">
            <input class="gate-input" id="gate-pass" type="password" name="pass" placeholder="Пароль" autocomplete="current-password" required aria-describedby="gate-hint gate-error" spellcheck="false" autocapitalize="off" autocorrect="off" enterkeyhint="go"{$invalid_attr}>
            <button class="gate-submit" type="submit">Войти <span class="gate-submit-arrow" aria-hidden="true">→</span></button>
          </div>
          {$error_html}
        </form>
      </div>
      <div class="gate-meta">
        <span>© Астровитянка. Книжный проект Terra Fantastica</span>
        <span class="gate-coord">Сектор 7</span>
      </div>
    </footer>
  </div>
</div>
</body>
</html>
HTML;
  }

}
