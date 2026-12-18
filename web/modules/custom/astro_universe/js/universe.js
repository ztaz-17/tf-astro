/**
 * @file
 * Вселенная: фильтры по типу, переключатель «Карта / Список» и пустые
 * состояния.
 *
 * Прогрессивное улучшение: без этого скрипта список, карта и ссылки-фильтры
 * (?type=...) уже работают (сервер прячет неподходящие точки через hidden).
 * Скрипт перехватывает клики по фильтрам, переключает hidden на месте и
 * обновляет адрес через history.replaceState, чтобы ссылку можно было
 * скопировать. Переключатель вида показывается только после инициализации
 * (класс .is-js на корне); по умолчанию видны и карта, и список.
 */

(function (Drupal) {
  'use strict';

  /**
   * Инициализирует страницу «Вселенная» один раз.
   *
   * @param {Element} root
   *   Корневой элемент [data-astro-universe].
   */
  function initUniverse(root) {
    if (root.getAttribute('data-universe-ready') === '1') {
      return;
    }

    var filters = Array.prototype.slice.call(root.querySelectorAll('[data-universe-filter]'));
    var points = Array.prototype.slice.call(root.querySelectorAll('.ast-map-point'));
    var cards = Array.prototype.slice.call(root.querySelectorAll('.ast-universe-card'));
    var viewButtons = Array.prototype.slice.call(root.querySelectorAll('[data-universe-view]'));

    // Страница без точек: фильтровать и переключать нечего.
    if (filters.length === 0 && cards.length === 0) {
      return;
    }

    root.setAttribute('data-universe-ready', '1');
    root.classList.add('is-js');

    var mapwrap = root.querySelector('.ast-universe-mapwrap');
    var list = root.querySelector('.ast-universe-list');
    var empty = root.querySelector('[data-universe-empty]');
    var mapEmpty = root.querySelector('[data-universe-map-empty]');
    var count = root.querySelector('[data-universe-count]');
    var live = root.querySelector('[data-universe-live]');

    var allowed = filters.map(function (link) {
      return link.getAttribute('data-universe-filter') || 'all';
    });

    var type = root.getAttribute('data-active-type') || 'all';
    var view = 'map';
    var params = null;

    try {
      params = new URLSearchParams(window.location.search);
    }
    catch (e) {
      params = null;
    }

    if (params) {
      var requestedType = params.get('type') || 'all';
      if (allowed.indexOf(requestedType) !== -1) {
        type = requestedType;
      }
      if (params.get('view') === 'list') {
        view = 'list';
      }
    }

    if (allowed.indexOf(type) === -1) {
      type = 'all';
    }

    /**
     * Обновляет адрес без записи в историю (ссылка остаётся копируемой).
     */
    function syncUrl() {
      if (!window.history || !history.replaceState) {
        return;
      }
      try {
        var url = new URL(window.location.href);
        if (type === 'all') {
          url.searchParams.delete('type');
        }
        else {
          url.searchParams.set('type', type);
        }
        if (view === 'list') {
          url.searchParams.set('view', 'list');
        }
        else {
          url.searchParams.delete('view');
        }
        history.replaceState(null, '', url.toString());
      }
      catch (e) {
        // Старые браузеры или file://: просто не меняем адрес.
      }
    }

    /**
     * Показывает точки выбранного типа и обновляет счётчики и пустые состояния.
     *
     * @param {boolean} announce
     *   Объявить результат в live-регионе (только по действию пользователя).
     */
    function applyFilter(announce) {
      var shown = 0;
      var mappedShown = 0;

      points.forEach(function (point) {
        var visible = type === 'all' || point.getAttribute('data-type') === type;
        point.hidden = !visible;
        if (visible) {
          mappedShown += 1;
        }
      });

      cards.forEach(function (card) {
        var visible = type === 'all' || card.getAttribute('data-type') === type;
        card.hidden = !visible;
        if (visible) {
          shown += 1;
        }
      });

      var none = shown === 0;

      if (empty) {
        empty.hidden = !none;
      }
      if (mapwrap) {
        mapwrap.hidden = none;
      }
      if (list) {
        list.hidden = none;
      }
      if (mapEmpty) {
        mapEmpty.hidden = none || mappedShown > 0;
      }
      if (count) {
        count.textContent = String(mappedShown);
      }
      if (live && announce) {
        live.textContent = none
          ? 'В этом разделе пока нет точек'
          : 'Показано точек: ' + shown;
      }

      filters.forEach(function (link) {
        var active = (link.getAttribute('data-universe-filter') || 'all') === type;
        link.classList.toggle('is-active', active);
        if (active) {
          link.setAttribute('aria-current', 'true');
        }
        else {
          link.removeAttribute('aria-current');
        }
      });
    }

    /**
     * Применяет вид «Карта / Список» к корню и кнопкам переключателя.
     */
    function applyView() {
      root.setAttribute('data-view', view);
      viewButtons.forEach(function (button) {
        var active = button.getAttribute('data-universe-view') === view;
        button.classList.toggle('is-active', active);
        button.setAttribute('aria-pressed', active ? 'true' : 'false');
      });
    }

    filters.forEach(function (link) {
      link.addEventListener('click', function (event) {
        event.preventDefault();
        type = link.getAttribute('data-universe-filter') || 'all';
        applyFilter(true);
        syncUrl();

        // После сброса фильтра ссылка исчезает вместе с пустым состоянием:
        // возвращаем фокус на первый чип фильтров.
        if (link.hasAttribute('data-filter-reset')) {
          var firstFilter = filters[0];
          if (firstFilter) {
            firstFilter.focus();
          }
        }
      });
    });

    viewButtons.forEach(function (button) {
      button.addEventListener('click', function () {
        view = button.getAttribute('data-universe-view') === 'list' ? 'list' : 'map';
        applyView();
        syncUrl();
      });
    });

    applyFilter(false);
    applyView();
  }

  Drupal.behaviors.astroUniverse = {
    attach: function (context) {
      var roots = context.querySelectorAll ? context.querySelectorAll('[data-astro-universe]') : [];
      Array.prototype.forEach.call(roots, initUniverse);
    }
  };

})(Drupal);
