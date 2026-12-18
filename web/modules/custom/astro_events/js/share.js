/**
 * @file
 * Кнопка копирования в компактном блоке «Поделиться».
 *
 * Внешние ссылки (VK, Telegram, WhatsApp, Одноклассники) работают обычными
 * <a> и без JavaScript. Скрипт только показывает кнопку копирования и
 * копирует заголовок + ссылку: сначала через Clipboard API, затем через
 * запасной execCommand. Содержимое кнопки не меняется: при успехе на неё
 * вешается класс is-copied (CSS показывает галочку вместо иконки копирования)
 * и меняются aria-label/title на «Скопировано». Если на странице несколько
 * блоков .ast-share, каждый обрабатывается по своим data-атрибутам.
 *
 * Разметку даёт theme/astro/templates/share.html.twig, стили - css/share.css.
 */
(function (Drupal) {
  'use strict';

  var SUCCESS_TEXT = 'Ссылка скопирована';
  var ERROR_TEXT = 'Не удалось скопировать. Скопируйте ссылку из адресной строки.';
  var COPIED_LABEL = 'Скопировано';
  var RESET_DELAY = 2000;

  /**
   * Копирует текст через Clipboard API, при отказе - через execCommand.
   *
   * @param {string} text
   *   Текст для копирования.
   *
   * @return {Promise<boolean>}
   *   TRUE, если копирование удалось.
   */
  function copyText(text) {
    if (
      window.isSecureContext &&
      navigator.clipboard &&
      typeof navigator.clipboard.writeText === 'function'
    ) {
      try {
        return navigator.clipboard.writeText(text).then(
          function () {
            return true;
          },
          function () {
            return fallbackCopy(text);
          }
        );
      }
      catch (error) {
        return Promise.resolve(fallbackCopy(text));
      }
    }
    return Promise.resolve(fallbackCopy(text));
  }

  /**
   * Запасной способ копирования через временную textarea.
   *
   * @param {string} text
   *   Текст для копирования.
   *
   * @return {boolean}
   *   TRUE, если execCommand вернул успех.
   */
  function fallbackCopy(text) {
    if (typeof document.execCommand !== 'function') {
      return false;
    }

    var textarea = document.createElement('textarea');
    textarea.value = text;
    textarea.setAttribute('readonly', '');
    textarea.setAttribute('aria-hidden', 'true');
    textarea.tabIndex = -1;
    textarea.style.position = 'fixed';
    textarea.style.top = '0';
    textarea.style.left = '-9999px';
    textarea.style.opacity = '0';
    document.body.appendChild(textarea);

    var selection = document.getSelection ? document.getSelection() : null;
    var previousRange = selection && selection.rangeCount > 0 ? selection.getRangeAt(0) : null;

    textarea.select();
    textarea.setSelectionRange(0, textarea.value.length);

    var copied = false;
    try {
      copied = document.execCommand('copy');
    }
    catch (error) {
      copied = false;
    }

    document.body.removeChild(textarea);
    if (selection) {
      selection.removeAllRanges();
      if (previousRange) {
        selection.addRange(previousRange);
      }
    }

    return copied;
  }

  /**
   * Инициализирует один блок шаринга.
   *
   * @param {HTMLElement} root
   *   Корневой элемент [data-ast-share].
   */
  function initShare(root) {
    if (root.dataset.astroShareReady === '1') {
      return;
    }
    root.dataset.astroShareReady = '1';

    var copyButton = root.querySelector('.ast-share__copy');
    if (!copyButton) {
      return;
    }

    var statusEl = root.querySelector('.ast-share__status');
    var defaultAriaLabel = copyButton.getAttribute('aria-label') || '';
    var defaultTitle = copyButton.getAttribute('title') || '';
    var resetTimer = null;

    // Ссылка и заголовок берутся из data-атрибутов блока; если их нет -
    // остаётся текущая страница.
    var shareUrl = (root.dataset.shareUrl || '').trim() || window.location.href;
    var shareTitle = (root.dataset.shareTitle || '').trim();
    var shareText = (root.dataset.shareText || '').trim() || shareTitle;

    // Кнопка скрыта в разметке: показываем, только если скрипт запустился.
    copyButton.hidden = false;

    /**
     * Показывает статус: успех читает скринридер, ошибку видно и глазами.
     *
     * @param {string} message
     *   Текст статуса.
     * @param {boolean} isError
     *   TRUE для ошибки.
     */
    function setStatus(message, isError) {
      if (!statusEl) {
        return;
      }
      statusEl.textContent = message;
      statusEl.classList.toggle('ast-share__status--error', Boolean(isError));
      statusEl.classList.toggle('ast-sr-only', !isError);
    }

    /**
     * Переключает состояние «Скопировано» без замены содержимого кнопки.
     *
     * @param {boolean} copied
     *   TRUE - показать галочку и подпись «Скопировано».
     */
    function setCopied(copied) {
      copyButton.classList.toggle('is-copied', copied);
      if (copied) {
        copyButton.setAttribute('aria-label', COPIED_LABEL);
        copyButton.setAttribute('title', COPIED_LABEL);
        return;
      }
      if (defaultAriaLabel) {
        copyButton.setAttribute('aria-label', defaultAriaLabel);
      }
      else {
        copyButton.removeAttribute('aria-label');
      }
      if (defaultTitle) {
        copyButton.setAttribute('title', defaultTitle);
      }
      else {
        copyButton.removeAttribute('title');
      }
    }

    copyButton.addEventListener('click', function () {
      if (copyButton.dataset.astroShareBusy === '1') {
        return;
      }
      copyButton.dataset.astroShareBusy = '1';

      var payload = shareText && shareText !== shareUrl
        ? shareText + ' ' + shareUrl
        : shareUrl;
      copyText(payload).then(function (copied) {
        copyButton.dataset.astroShareBusy = '0';
        if (resetTimer) {
          window.clearTimeout(resetTimer);
          resetTimer = null;
        }
        if (copied) {
          setStatus(SUCCESS_TEXT, false);
          setCopied(true);
          resetTimer = window.setTimeout(function () {
            setCopied(false);
            setStatus('', false);
            resetTimer = null;
          }, RESET_DELAY);
          return;
        }
        setCopied(false);
        setStatus(ERROR_TEXT, true);
      });
    });
  }

  Drupal.behaviors.astroShare = {
    attach: function (context) {
      var blocks = context.querySelectorAll('[data-ast-share]');
      Array.prototype.forEach.call(blocks, initShare);
    }
  };
})(Drupal);
