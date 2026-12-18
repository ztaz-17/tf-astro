/**
 * @file
 * Прогрессивное улучшение страницы опроса.
 *
 * Базовый сценарий работает без JS: обычный POST формы, редирект на страницу
 * опроса, результаты и статусы приходят с сервера. JS добавляет только:
 * - защиту от двойного клика по кнопке голосования (кнопка блокируется на
 *   время отправки, форма получает aria-busy);
 * - плавное появление полос результатов (ширина задаётся переменной
 *   --ast-poll-fill в разметке; при prefers-reduced-motion анимация не нужна).
 */
(function (Drupal, once) {
  'use strict';

  /**
   * Блокирует повторную отправку формы после первого клика.
   *
   * @param {HTMLFormElement} form
   *   Форма голосования.
   */
  function guardSubmit(form) {
    form.addEventListener('submit', function (event) {
      if (form.dataset.astroPollSubmitting === '1') {
        event.preventDefault();
        return;
      }
      form.dataset.astroPollSubmitting = '1';
      form.setAttribute('aria-busy', 'true');
      var button = form.querySelector('button[type="submit"], input[type="submit"]');
      if (button) {
        // Не отключаем кнопку через disabled: иначе её значение не уйдёт,
        // а форма может не отправиться в некоторых браузерах. Достаточно
        // визуального состояния и флага выше.
        button.classList.add('is-submitting');
        button.setAttribute('aria-disabled', 'true');
      }
    }, { passive: false });

    // Если пользователь вернулся назад из кэша браузера, снимаем блокировку.
    window.addEventListener('pageshow', function () {
      if (form.dataset.astroPollSubmitting === '1') {
        delete form.dataset.astroPollSubmitting;
        form.removeAttribute('aria-busy');
        var button = form.querySelector('button[type="submit"], input[type="submit"]');
        if (button) {
          button.classList.remove('is-submitting');
          button.removeAttribute('aria-disabled');
        }
      }
    });
  }

  /**
   * Анимирует полосы результатов от нуля до значения --ast-poll-fill.
   *
   * @param {HTMLElement} fill
   *   Полоса результата (.ast-poll-result__fill).
   */
  function animateBar(fill) {
    var reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    if (reduced || !window.requestAnimationFrame) {
      return;
    }
    fill.style.width = '0%';
    window.requestAnimationFrame(function () {
      fill.style.width = '';
    });
  }

  Drupal.behaviors.astroPoll = {
    attach: function (context) {
      once('astroPollForm', '[data-astro-poll-form]', context).forEach(guardSubmit);
      once('astroPollBar', '.ast-poll-result__fill', context).forEach(animateBar);
    }
  };
})(Drupal, once);
