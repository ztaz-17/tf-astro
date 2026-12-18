/**
 * @file
 * Мобильное меню шапки «Астровитянки».
 *
 * Поведение (disclosure, без focus trap):
 * - бургер открывает/закрывает панель .ast-mobile-menu;
 * - aria-expanded и aria-label бургера синхронизированы с состоянием;
 * - при открытии фокус уходит на первую ссылку меню, при закрытии по Esc
 *   или повторному клику по бургеру возвращается на бургер;
 * - закрытие по Esc, клику вне панели, клику по ссылке и при ресайзе >= 1200px.
 */
(function (Drupal) {
  'use strict';

  var DESKTOP_NAV = 1200;

  Drupal.behaviors.astroNav = {
    attach: function () {
      var header = document.querySelector('.ast-header');
      var burger = header ? header.querySelector('.ast-burger') : null;
      var menu = document.getElementById('ast-mobile-menu');

      if (!header || !burger || !menu || header.getAttribute('data-ast-nav-ready') === 'true') {
        return;
      }
      header.setAttribute('data-ast-nav-ready', 'true');

      var desktop = window.matchMedia ? window.matchMedia('(min-width: ' + DESKTOP_NAV + 'px)') : null;

      function setOpen(open, moveFocus) {
        if (open) {
          menu.hidden = false;
          burger.setAttribute('aria-expanded', 'true');
          burger.setAttribute('aria-label', 'Закрыть меню');
          if (moveFocus) {
            var first = menu.querySelector('a[href]');
            if (first) {
              first.focus();
            }
          }
          return;
        }

        menu.hidden = true;
        burger.setAttribute('aria-expanded', 'false');
        burger.setAttribute('aria-label', 'Открыть меню');
        if (moveFocus) {
          burger.focus();
        }
      }

      burger.addEventListener('click', function () {
        setOpen(menu.hidden, true);
      });

      menu.addEventListener('click', function (event) {
        var target = event.target;
        if (target && target.closest && target.closest('a')) {
          setOpen(false, false);
        }
      });

      document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && !menu.hidden) {
          setOpen(false, true);
        }
      });

      document.addEventListener('click', function (event) {
        var target = event.target;
        if (menu.hidden || !target) {
          return;
        }
        if (!menu.contains(target) && !burger.contains(target)) {
          setOpen(false, false);
        }
      });

      if (desktop) {
        var onDesktopChange = function (event) {
          if (event.matches) {
            setOpen(false, false);
          }
        };
        if (desktop.addEventListener) {
          desktop.addEventListener('change', onDesktopChange);
        }
        else if (desktop.addListener) {
          desktop.addListener(onDesktopChange);
        }
      }
    }
  };
})(Drupal);
