/**
 * @file
 * Прогрессивные улучшения форума: подсказка о выбранных изображениях.
 *
 * Обязательной логики нет: сортировки, поиск, модерация, отправка темы и
 * ответа работают без JavaScript.
 */
(function (Drupal, once) {
  'use strict';

  Drupal.behaviors.astroForum = {
    attach: function (context) {
      once('astroForumFiles', 'input[type="file"].ast-forum-form__file, input[type="file"].ast-comment-form__file', context).forEach(function (input) {
        var form = input.closest('form');
        if (!form) {
          return;
        }
        var hintId = input.id + '--astro-count';
        var hint = form.querySelector('#' + CSS.escape(hintId));
        if (!hint) {
          hint = document.createElement('p');
          hint.id = hintId;
          hint.className = 'ast-field__hint ast-forum-form__hint';
          hint.setAttribute('aria-live', 'polite');
          input.insertAdjacentElement('afterend', hint);
        }
        var update = function () {
          var count = input.files ? input.files.length : 0;
          if (count > 0) {
            hint.textContent = 'Выбрано файлов: ' + count + '. Изображения загрузятся после отправки формы.';
          }
          else {
            hint.textContent = '';
          }
        };
        input.addEventListener('change', update);
        update();
      });
    }
  };
})(Drupal, once);
