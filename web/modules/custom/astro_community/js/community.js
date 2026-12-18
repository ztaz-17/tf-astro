/**
 * @file
 * Интерактивность сообщества: лайки, подписка, встроенный ответ, «Показать ещё».
 *
 * Все действия работают и без JavaScript: лайк и подписка - обычные POST-формы
 * с редиректом, ответ - ссылка на страницу формы, «Показать ещё» - обычная
 * ссылка на следующую страницу. Скрипт лишь улучшает сценарий.
 */
(function (Drupal, once) {
  'use strict';

  const MESSAGES = {
    submitting: 'Отправляем...',
    loadingMore: 'Загружаем ещё комментарии...',
    allLoaded: 'Вы дошли до конца обсуждения.',
    loadError: 'Не удалось загрузить комментарии. Попробуйте ещё раз.',
    sendError: 'Не удалось отправить комментарий. Попробуйте ещё раз.'
  };

  /**
   * Показывает текст в скрытом live-регионе формы.
   */
  function setStatus(form, selector, text) {
    const el = form.querySelector(selector);
    if (el) {
      el.textContent = text || '';
    }
  }

  /**
   * Переключает лайк через AJAX; при ошибке оставляет состояние прежним.
   */
  async function toggleLike(form, button) {
    const originalPressed = button.getAttribute('aria-pressed') === 'true';
    const countEl = form.querySelector('[data-astro-like-count]');
    const originalCount = countEl ? countEl.textContent : '';
    button.setAttribute('aria-busy', 'true');
    button.disabled = true;

    try {
      const response = await fetch(form.action, {
        method: 'POST',
        body: new FormData(form),
        credentials: 'same-origin',
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
      });
      const data = await response.json().catch(function () {
        return {};
      });
      if (!response.ok) {
        throw new Error(data.error || form.dataset.messageError);
      }

      const liked = !!data.liked;
      const count = String(data.count);
      button.setAttribute('aria-pressed', liked ? 'true' : 'false');
      const template = liked ? form.dataset.labelPressed : form.dataset.labelUnpressed;
      if (template) {
        button.setAttribute('aria-label', template.replace('{count}', count));
      }
      if (countEl) {
        countEl.textContent = count;
      }
      setStatus(form, '[data-astro-like-status]', data.message || (liked ? form.dataset.messageAdded : form.dataset.messageRemoved));
    }
    catch (error) {
      button.setAttribute('aria-pressed', originalPressed ? 'true' : 'false');
      if (countEl) {
        countEl.textContent = originalCount;
      }
      setStatus(form, '[data-astro-like-status]', error && error.message ? error.message : form.dataset.messageError);
    }
    finally {
      button.removeAttribute('aria-busy');
      button.disabled = false;
    }
  }

  /**
   * Переключает подписку на обсуждение через AJAX.
   */
  async function toggleSubscribe(form, button) {
    const labelEl = form.querySelector('[data-astro-subscribe-label]');
    const originalSubscribed = button.getAttribute('aria-pressed') === 'true';
    const originalLabel = labelEl ? labelEl.textContent : '';
    button.setAttribute('aria-busy', 'true');
    button.disabled = true;

    try {
      const response = await fetch(form.action, {
        method: 'POST',
        body: new FormData(form),
        credentials: 'same-origin',
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
      });
      const data = await response.json().catch(function () {
        return {};
      });
      if (!response.ok) {
        throw new Error(data.error || form.dataset.messageError);
      }

      const subscribed = !!data.subscribed;
      button.setAttribute('aria-pressed', subscribed ? 'true' : 'false');
      button.classList.toggle('is-subscribed', subscribed);
      if (labelEl) {
        labelEl.textContent = subscribed ? form.dataset.labelUnsubscribe : form.dataset.labelSubscribe;
      }
      const note = form.parentElement ? form.parentElement.querySelector('[data-astro-subscribe-note]') : null;
      if (note) {
        note.hidden = !subscribed;
        note.textContent = subscribed ? form.dataset.noteSubscribed : form.dataset.noteUnsubscribed;
      }
      setStatus(form, '[data-astro-subscribe-status]', data.message || (subscribed ? form.dataset.messageSubscribed : form.dataset.messageUnsubscribed));
    }
    catch (error) {
      button.setAttribute('aria-pressed', originalSubscribed ? 'true' : 'false');
      button.classList.toggle('is-subscribed', originalSubscribed);
      if (labelEl) {
        labelEl.textContent = originalLabel;
      }
      setStatus(form, '[data-astro-subscribe-status]', error && error.message ? error.message : form.dataset.messageError);
    }
    finally {
      button.removeAttribute('aria-busy');
      button.disabled = false;
    }
  }

  /**
   * Открывает/закрывает встроенную форму ответа.
   */
  function toggleReply(link) {
    const id = link.getAttribute('aria-controls');
    const box = id ? document.getElementById(id) : null;
    if (!box) {
      // Формы нет (нет прав или глубины) - уходим на страницу ответа.
      return;
    }
    const isOpen = !box.hidden;
    if (isOpen) {
      box.hidden = true;
      link.setAttribute('aria-expanded', 'false');
      return;
    }

    // Одновременно открыта только одна форма ответа.
    document.querySelectorAll('.ast-reply:not([hidden])').forEach(function (other) {
      other.hidden = true;
      const otherId = other.id;
      const otherLink = document.querySelector('[data-astro-reply-toggle][aria-controls="' + otherId + '"]');
      if (otherLink) {
        otherLink.setAttribute('aria-expanded', 'false');
      }
    });

    box.hidden = false;
    link.setAttribute('aria-expanded', 'true');
    const textarea = box.querySelector('textarea');
    if (textarea) {
      textarea.focus({ preventScroll: true });
    }
    box.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
  }

  /**
   * Закрывает встроенную форму ответа по кнопке «Отменить ответ».
   */
  function cancelReply(button) {
    const box = button.closest('.ast-reply');
    if (!box) {
      return;
    }
    const form = box.querySelector('form');
    if (form) {
      form.reset();
      form.querySelectorAll('.form-item--error, .error').forEach(function (el) {
        el.classList.remove('form-item--error', 'error');
      });
      form.querySelectorAll('[aria-invalid="true"]').forEach(function (el) {
        el.removeAttribute('aria-invalid');
      });
      form.querySelectorAll('.form-item--error-message, .form-item__error-message').forEach(function (el) {
        el.remove();
      });
    }
    box.hidden = true;
    const link = document.querySelector('[data-astro-reply-toggle][aria-controls="' + box.id + '"]');
    if (link) {
      link.setAttribute('aria-expanded', 'false');
    }
  }

  /**
   * Догружает следующую страницу комментариев и добавляет её в дерево.
   */
  async function loadMore(link) {
    const section = link.closest('.ast-comments');
    if (!section) {
      window.location.href = link.href;
      return;
    }
    const currentList = section.querySelector(':scope > .ast-comment-list');
    if (!currentList) {
      window.location.href = link.href;
      return;
    }

    const originalLabel = link.textContent;
    link.textContent = MESSAGES.loadingMore;
    link.setAttribute('aria-busy', 'true');
    link.classList.add('is-loading');

    try {
      const response = await fetch(link.href, {
        credentials: 'same-origin',
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
      });
      if (!response.ok) {
        throw new Error('load failed');
      }
      const html = await response.text();
      const doc = new DOMParser().parseFromString(html, 'text/html');
      const newSection = doc.querySelector('.ast-comments');
      const newList = newSection ? newSection.querySelector(':scope > .ast-comment-list') : null;
      const newMoreWrap = newSection ? newSection.querySelector('.ast-comments__more-wrap') : null;
      if (!newSection || !newList) {
        throw new Error('no comments in response');
      }

      Array.prototype.forEach.call(newList.children, function (item) {
        currentList.appendChild(document.importNode(item, true));
      });

      // Счётчик мог измениться, пока страница была открыта.
      const newCount = newSection.querySelector('.ast-comments__count');
      const countEl = section.querySelector('.ast-comments__count');
      if (newCount && countEl) {
        countEl.textContent = newCount.textContent;
      }

      const oldMoreWrap = section.querySelector('.ast-comments__more-wrap');
      if (newMoreWrap && oldMoreWrap) {
        oldMoreWrap.replaceWith(document.importNode(newMoreWrap, true));
      }
      else if (!newMoreWrap && oldMoreWrap) {
        oldMoreWrap.remove();
        const note = document.createElement('p');
        note.className = 'ast-comments__all-loaded';
        note.textContent = MESSAGES.allLoaded;
        currentList.after(note);
      }

      if (window.Drupal && Drupal.attachBehaviors) {
        Drupal.attachBehaviors(section, window.drupalSettings);
      }
    }
    catch (error) {
      // При сбое возвращаем обычную ссылку и переходим на следующую страницу.
      link.textContent = originalLabel;
      link.removeAttribute('aria-busy');
      link.classList.remove('is-loading');
      const status = section.querySelector('.ast-comments__more-status');
      if (status) {
        status.textContent = MESSAGES.loadError;
      }
      else {
        window.location.href = link.href;
      }
    }
  }

  /**
   * Убирает ошибки AJAX-валидации из формы комментария.
   */
  function clearFormErrors(form) {
    form.querySelectorAll('.ast-comment-form__ajax-errors').forEach(function (el) {
      el.remove();
    });
    const textarea = form.querySelector('textarea');
    if (textarea) {
      textarea.removeAttribute('aria-invalid');
      const item = textarea.closest('.form-item');
      if (item) {
        item.classList.remove('form-item--error');
      }
    }
  }

  /**
   * Показывает ошибки валидации/антиспама прямо в форме, без перезагрузки.
   */
  function showFormErrors(form, messages) {
    clearFormErrors(form);
    const list = document.createElement('ul');
    list.className = 'ast-form-errors ast-comment-form__ajax-errors';
    list.setAttribute('role', 'alert');
    messages.forEach(function (message) {
      const item = document.createElement('li');
      item.textContent = String(message);
      list.appendChild(item);
    });
    const actions = form.querySelector('.form-actions');
    if (actions && actions.parentNode) {
      actions.parentNode.insertBefore(list, actions);
    }
    else {
      form.appendChild(list);
    }
    const textarea = form.querySelector('textarea');
    if (textarea) {
      textarea.setAttribute('aria-invalid', 'true');
      const item = textarea.closest('.form-item');
      if (item) {
        item.classList.add('form-item--error');
      }
      textarea.focus();
    }
    list.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
  }

  /**
   * Откатывается на обычную отправку формы, если AJAX недоступен.
   */
  function fallbackNativeSubmit(form, submitter) {
    form.dataset.astroAjaxFallback = '1';
    if (submitter && typeof submitter.click === 'function') {
      submitter.click();
    }
    else if (typeof form.requestSubmit === 'function') {
      form.requestSubmit();
    }
  }

  /**
   * После успешного AJAX-сохранения обновляет блок комментариев без
   * перезагрузки страницы. На странице ответа просто переходит к материалу.
   */
  async function reloadCommentsAfterSubmit(result) {
    const section = document.querySelector('.ast-comments');
    const targetUrl = result.url + (result.anchor ? '#' + result.anchor : '');
    if (!section) {
      window.location.href = targetUrl;
      return;
    }

    try {
      const response = await fetch(result.url, {
        credentials: 'same-origin',
        cache: 'no-store'
      });
      if (!response.ok) {
        throw new Error('load failed');
      }
      const html = await response.text();
      const doc = new DOMParser().parseFromString(html, 'text/html');
      const newSection = doc.querySelector('.ast-comments');
      if (!newSection) {
        throw new Error('no comments section');
      }
      const imported = document.importNode(newSection, true);
      section.replaceWith(imported);

      if (result.message) {
        const status = document.createElement('p');
        status.className = 'ast-comments__status';
        status.setAttribute('role', 'status');
        status.textContent = result.message;
        const head = imported.querySelector('.ast-comments__head');
        if (head) {
          head.after(status);
        }
        else {
          imported.prepend(status);
        }
      }

      if (window.history && window.history.replaceState) {
        window.history.replaceState(null, '', targetUrl);
      }
      if (window.Drupal && Drupal.attachBehaviors) {
        Drupal.attachBehaviors(imported, window.drupalSettings);
      }
      const anchorEl = result.anchor ? document.getElementById(result.anchor) : null;
      if (anchorEl) {
        anchorEl.scrollIntoView({ behavior: 'smooth', block: 'start' });
      }
      else {
        imported.scrollIntoView({ behavior: 'smooth', block: 'start' });
      }
    }
    catch (error) {
      // Если не удалось получить обновлённый блок - обычный переход.
      window.location.href = targetUrl;
    }
  }

  /**
   * Отправляет новый комментарий/ответ через AJAX.
   */
  async function submitCommentAjax(form, submitter) {
    const contextInput = form.querySelector('input[name="astro_community_ajax"]');
    const tokenInput = form.querySelector('input[name="astro_community_ajax_token"]');
    const textarea = form.querySelector('textarea');
    if (!contextInput || !tokenInput) {
      fallbackNativeSubmit(form, submitter);
      return;
    }
    let context;
    try {
      context = JSON.parse(contextInput.value);
    }
    catch (error) {
      fallbackNativeSubmit(form, submitter);
      return;
    }

    const isInput = submitter && submitter.tagName === 'INPUT';
    const originalLabel = submitter ? (isInput ? submitter.value : submitter.textContent) : '';
    const body = textarea ? textarea.value : '';

    clearFormErrors(form);
    if (submitter) {
      submitter.disabled = true;
      submitter.setAttribute('aria-busy', 'true');
      if (isInput) {
        submitter.value = MESSAGES.submitting;
      }
      else {
        submitter.textContent = MESSAGES.submitting;
      }
    }

    const data = new FormData();
    data.set('astro_community_ajax', JSON.stringify(context));
    data.set('astro_community_ajax_token', tokenInput.value);
    data.set('body', body);

    const restore = function () {
      if (submitter) {
        submitter.disabled = false;
        submitter.removeAttribute('aria-busy');
        if (isInput) {
          submitter.value = originalLabel;
        }
        else {
          submitter.textContent = originalLabel;
        }
      }
    };

    try {
      const response = await fetch(context.endpoint, {
        method: 'POST',
        body: data,
        credentials: 'same-origin',
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
      });
      let result = null;
      try {
        result = await response.json();
      }
      catch (error) {
        result = null;
      }

      if (!result) {
        // Сервер ответил не JSON (например, 403 до контроллера) - обычная отправка.
        restore();
        fallbackNativeSubmit(form, submitter);
        return;
      }
      if (!result.ok) {
        restore();
        showFormErrors(form, result.errors || [result.message || MESSAGES.sendError]);
        return;
      }

      // Успех: форма исчезнет вместе с обновлённым блоком комментариев.
      await reloadCommentsAfterSubmit(result);
    }
    catch (error) {
      restore();
      fallbackNativeSubmit(form, submitter);
    }
  }

  Drupal.behaviors.astroCommunity = {
    attach: function (context) {
      once('astro-community', 'html', context).forEach(function () {
        // Лайк и подписка: обычная форма + AJAX-перехват.
        document.addEventListener('submit', function (event) {
          const form = event.target;
          if (!(form instanceof HTMLFormElement)) {
            return;
          }

          if (form.matches('form[data-astro-like]')) {
            event.preventDefault();
            const button = form.querySelector('[data-astro-like-button]');
            if (button && !button.disabled) {
              toggleLike(form, button);
            }
            return;
          }

          if (form.matches('form[data-astro-subscribe]')) {
            event.preventDefault();
            const button = form.querySelector('[data-astro-subscribe-button]');
            if (button && !button.disabled) {
              toggleSubscribe(form, button);
            }
            return;
          }

          if (form.matches('.ast-comment-form')) {
            const submitter = event.submitter || form.querySelector('input[type="submit"]:not([id*="preview"]), button[type="submit"]:not([data-astro-reply-cancel])');
            const label = submitter ? String(submitter.value || submitter.textContent || '') : '';
            const isPreview = !!submitter && (String(submitter.id || '').indexOf('preview') !== -1 || label.toLowerCase().indexOf('предпросмотр') !== -1);

            if (!isPreview && form.querySelector('input[name="astro_community_ajax"]')) {
              if (form.dataset.astroAjaxFallback === '1') {
                // Откат на обычный POST: даём форме отправиться как обычно.
                delete form.dataset.astroAjaxFallback;
                return;
              }
              event.preventDefault();
              if (!form.dataset.astroSubmitting) {
                form.dataset.astroSubmitting = '1';
                submitCommentAjax(form, submitter).finally(function () {
                  delete form.dataset.astroSubmitting;
                });
              }
              return;
            }

            // Обычная отправка (редактирование, предпросмотр, откат):
            // после начала отправки меняем подпись кнопки, не мешая Form API
            // получить значение кнопки.
            if (submitter && !submitter.disabled) {
              window.setTimeout(function () {
                submitter.setAttribute('aria-busy', 'true');
                if (submitter.tagName === 'INPUT') {
                  submitter.value = MESSAGES.submitting;
                }
                else {
                  submitter.textContent = MESSAGES.submitting;
                }
              }, 0);
            }
          }
        });

        // Делегированные клики: ответ, отмена ответа, «Показать ещё».
        document.addEventListener('click', function (event) {
          const target = event.target instanceof Element ? event.target : null;
          if (!target) {
            return;
          }

          const replyLink = target.closest('[data-astro-reply-toggle]');
          if (replyLink) {
            const box = document.getElementById(replyLink.getAttribute('aria-controls') || '');
            if (box && box.classList.contains('ast-reply')) {
              event.preventDefault();
              toggleReply(replyLink);
            }
            return;
          }

          const cancelButton = target.closest('[data-astro-reply-cancel]');
          if (cancelButton) {
            event.preventDefault();
            cancelReply(cancelButton);
            return;
          }

          const moreLink = target.closest('[data-astro-more]');
          if (moreLink) {
            event.preventDefault();
            if (!moreLink.classList.contains('is-loading')) {
              loadMore(moreLink);
            }
          }
        });

        // Форма ответа, открытая после ошибки валидации, сразу доступна.
        document.querySelectorAll('.ast-reply:not([hidden])').forEach(function (box) {
          const link = document.querySelector('[data-astro-reply-toggle][aria-controls="' + box.id + '"]');
          if (link) {
            link.setAttribute('aria-expanded', 'true');
          }
        });
      });
    }
  };
})(Drupal, once);
