/**
 * @file
 * Astro Contest: прогрессивные улучшения форм.
 *
 * - счётчик знаков описания заявки и подсветка превышения лимита;
 * - клиентская проверка файла (размер и формат) до отправки;
 * - подсчёт суммы баллов жюри в форме оценки.
 *
 * Серверные проверки остаются в EntryFormHelper и ContestJuryManager:
 * без JS формы работают так же.
 */
(function (Drupal, once) {
  'use strict';

  /**
   * Русская форма слова для числа.
   */
  function plural(number, one, few, many) {
    var mod10 = Math.abs(number) % 10;
    var mod100 = Math.abs(number) % 100;
    if (mod10 === 1 && mod100 !== 11) {
      return one;
    }
    if (mod10 >= 2 && mod10 <= 4 && (mod100 < 12 || mod100 > 14)) {
      return few;
    }
    return many;
  }

  /**
   * Форматирует число с пробелами: 10000 -> «10 000».
   */
  function formatNumber(value) {
    return String(value).replace(/\B(?=(\d{3})+(?!\d))/g, '\u00a0');
  }

  Drupal.behaviors.astroContestEntryForm = {
    attach: function (context) {
      // Счётчик знаков описания.
      once('astro-entry-description', '[data-astro-entry-description]', context).forEach(function (textarea) {
        var form = textarea.closest('form');
        var counter = form ? form.querySelector('[data-astro-entry-counter]') : null;
        if (!counter) {
          return;
        }
        var max = parseInt(textarea.getAttribute('data-max') || (form && form.getAttribute('data-astro-entry-max')) || '10000', 10);
        var field = textarea.closest('.ast-field') || textarea.parentElement;

        function update() {
          var length = textarea.value.length;
          var over = length > max;
          counter.textContent = formatNumber(length) + ' / ' + formatNumber(max);
          counter.classList.toggle('is-error', over);
          if (field) {
            field.classList.toggle('ast-field--error', over);
          }
          textarea.setAttribute('aria-invalid', over ? 'true' : 'false');
        }

        textarea.addEventListener('input', update);
        update();
      });

      // Проверка файла до отправки.
      once('astro-entry-file', '.ast-entry-form input[type="file"]', context).forEach(function (input) {
        var form = input.closest('form');
        var errorBox = form ? form.querySelector('[data-astro-file-error]') : null;
        var maxBytes = parseInt((form && form.getAttribute('data-astro-file-max')) || '0', 10);
        var allowed = ['pdf', 'jpg', 'jpeg', 'png', 'webp'];

        function showError(message) {
          if (errorBox) {
            errorBox.textContent = message || '';
            errorBox.hidden = !message;
          }
          input.setAttribute('aria-invalid', message ? 'true' : 'false');
        }

        input.addEventListener('change', function () {
          showError('');
          var file = input.files && input.files[0];
          if (!file) {
            return;
          }
          var extension = (file.name.split('.').pop() || '').toLowerCase();
          if (allowed.indexOf(extension) === -1) {
            showError('Формат файла не поддерживается. Нужен PDF, JPG, PNG или WebP.');
            input.value = '';
            return;
          }
          if (maxBytes > 0 && file.size > maxBytes) {
            var maxMb = Math.round(maxBytes / (1024 * 1024));
            showError('Файл больше ' + maxMb + ' МБ. Уменьшите размер файла и загрузите снова.');
            input.value = '';
          }
        });
      });
    }
  };

  Drupal.behaviors.astroContestJuryForm = {
    attach: function (context) {
      once('astro-jury-total', '[data-astro-jury-form]', context).forEach(function (form) {
        var inputs = Array.prototype.slice.call(form.querySelectorAll('[data-astro-jury-score]'));
        var wrap = form.querySelector('[data-astro-jury-total-wrap]');
        if (!inputs.length || !wrap) {
          return;
        }
        var max = parseInt(wrap.getAttribute('data-astro-jury-max') || '0', 10);
        var output = wrap.querySelector('[data-astro-jury-total]');

        function update() {
          var total = 0;
          inputs.forEach(function (input) {
            var value = parseInt(input.value, 10);
            if (!isNaN(value)) {
              total += value;
            }
          });
          if (output) {
            output.textContent = String(total);
          }
          wrap.setAttribute('data-astro-jury-current', String(total));
          var hint = form.querySelector('.ast-jury-total__hint');
          if (hint) {
            hint.textContent = 'Сумма баллов: ' + total + ' из ' + max;
          }
        }

        inputs.forEach(function (input) {
          input.addEventListener('input', update);
          input.addEventListener('change', update);
        });
        update();
      });
    }
  };

  // Экспорт для отладки в консоли (не обязателен для работы).
  Drupal.astroContest = Drupal.astroContest || {};
  Drupal.astroContest.plural = plural;
})(Drupal, once);
