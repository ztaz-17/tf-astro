/**
 * @file
 * Главная страница: актуализация относительного времени тем форума.
 *
 * Сервер отдаёт готовую подпись («5 минут назад»), но страница может лежать
 * в кэше до часа. Скрипт пересчитывает время по timestamp из data-атрибута,
 * чтобы подпись не отставала от реальности. Без JS остаётся серверный текст:
 * разметка читается и работает без скрипта.
 *
 * Разметку даёт templates/blocks/community.html.twig, стили - css/home.css.
 */
(function (Drupal) {
  'use strict';

  /**
   * Русское склонение существительного при числе.
   *
   * @param {number} n
   *   Число.
   * @param {string} one
   *   Форма для 1, 21, 31...
   * @param {string} few
   *   Форма для 2-4, 22-24...
   * @param {string} many
   *   Форма для 5-20, 25-30...
   *
   * @return {string}
   *   Нужная форма слова.
   */
  function plural(n, one, few, many) {
    var mod10 = n % 10;
    var mod100 = n % 100;
    if (mod10 === 1 && mod100 !== 11) {
      return one;
    }
    if (mod10 >= 2 && mod10 <= 4 && (mod100 < 12 || mod100 > 14)) {
      return few;
    }
    return many;
  }

  /**
   * Подпись относительного времени по Unix timestamp.
   *
   * @param {number} timestamp
   *   Время события в секундах.
   *
   * @return {string}
   *   «только что», «5 минут назад», «вчера» или дата дд.мм.гггг.
   */
  function formatRelative(timestamp) {
    var now = Math.floor(Date.now() / 1000);
    var diff = Math.max(0, now - timestamp);
    if (diff < 60) {
      return 'только что';
    }
    var value;
    if (diff < 3600) {
      value = Math.floor(diff / 60);
      return value + ' ' + plural(value, 'минуту', 'минуты', 'минут') + ' назад';
    }
    if (diff < 86400) {
      value = Math.floor(diff / 3600);
      return value + ' ' + plural(value, 'час', 'часа', 'часов') + ' назад';
    }
    if (diff < 172800) {
      return 'вчера';
    }
    if (diff < 604800) {
      value = Math.floor(diff / 86400);
      return value + ' ' + plural(value, 'день', 'дня', 'дней') + ' назад';
    }
    var date = new Date(timestamp * 1000);
    var day = String(date.getDate());
    var month = String(date.getMonth() + 1);
    if (day.length < 2) {
      day = '0' + day;
    }
    if (month.length < 2) {
      month = '0' + month;
    }
    return day + '.' + month + '.' + date.getFullYear();
  }

  /**
   * Обновляет все подписи времени внутри главной.
   *
   * @param {HTMLElement} root
   *   Корневой элемент [data-astro-home].
   */
  function refreshTimes(root) {
    var nodes = root.querySelectorAll('[data-astro-home-time]');
    Array.prototype.forEach.call(nodes, function (node) {
      var timestamp = parseInt(node.getAttribute('data-astro-home-time') || '', 10);
      if (!isFinite(timestamp) || timestamp <= 0) {
        return;
      }
      node.textContent = formatRelative(timestamp);
    });
  }

  Drupal.behaviors.astroHome = {
    attach: function (context) {
      var roots = context.querySelectorAll('[data-astro-home]');
      Array.prototype.forEach.call(roots, function (root) {
        if (root.dataset.astroHomeReady === '1') {
          return;
        }
        root.dataset.astroHomeReady = '1';
        refreshTimes(root);
        // Раз в минуту обновляем подписи, пока страница открыта.
        window.setInterval(function () {
          refreshTimes(root);
        }, 60000);
      });
    }
  };
})(Drupal);
