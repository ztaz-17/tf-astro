/**
 * @file
 * Карусель обложек: стрелки, точки, свайп, клавиатура и ARIA.
 *
 * Разметку даёт шаблон темы components/cover-carousel.html.twig
 * (data-ast-carousel). Без JS слайды просто стоят друг под другом, а
 * управление скрыто атрибутом hidden; скрипт включает карусель, только если
 * слайдов больше одного. Слайды - картинки, поэтому inert/aria-hidden на
 * неактивных не мешает фокусу и не ломает чтение с экранным диктором.
 */
(function (Drupal) {
  'use strict';

  /**
   * Инициализирует одну карусель.
   *
   * @param {Element} root
   *   Корневой элемент [data-ast-carousel].
   */
  function initCarousel(root) {
    if (root.getAttribute('data-carousel-ready') === '1') {
      return;
    }

    var track = root.querySelector('[data-carousel-track]');
    var viewport = root.querySelector('[data-carousel-viewport]');
    var controls = root.querySelector('[data-carousel-controls]');
    var prev = root.querySelector('[data-carousel-prev]');
    var next = root.querySelector('[data-carousel-next]');
    var status = root.querySelector('[data-carousel-status]');
    var slides = Array.prototype.slice.call(root.querySelectorAll('[data-carousel-slide]'));
    var dots = Array.prototype.slice.call(root.querySelectorAll('[data-carousel-dot]'));

    if (!track || !viewport || slides.length === 0) {
      return;
    }

    root.setAttribute('data-carousel-ready', '1');
    root.classList.add('is-ready');

    // Один слайд: карусель не нужна, просто показываем его.
    if (slides.length === 1) {
      slides[0].classList.add('is-active');
      slides[0].removeAttribute('aria-hidden');
      slides[0].removeAttribute('inert');
      return;
    }

    root.classList.add('is-carousel');
    if (controls) {
      controls.hidden = false;
    }

    var state = {
      index: Math.max(0, slides.findIndex(function (slide) {
        return slide.classList.contains('is-active');
      })),
      pointerId: null,
      startX: 0,
      startY: 0,
    };
    if (state.index < 0) {
      state.index = 0;
    }

    /**
     * Подпись слайда для озвучивания.
     *
     * @param {Element} slide
     *   Слайд.
     * @return {string}
     *   Текст подписи.
     */
    function slideCaption(slide) {
      var caption = slide.querySelector('.ast-carousel__caption');
      return caption ? caption.textContent.replace(/\s+/g, ' ').trim() : '';
    }

    /**
     * Показывает слайд с номером index (по кругу).
     *
     * @param {number} index
     *   Новый индекс.
     * @param {boolean} announce
     *   Объявить смену слайда в live-регионе.
     */
    function show(index, announce) {
      var count = slides.length;
      state.index = ((index % count) + count) % count;

      track.style.transform = 'translate3d(-' + (state.index * 100) + '%, 0, 0)';

      slides.forEach(function (slide, i) {
        var active = i === state.index;
        slide.classList.toggle('is-active', active);
        if (active) {
          slide.removeAttribute('aria-hidden');
          slide.removeAttribute('inert');
        }
        else {
          slide.setAttribute('aria-hidden', 'true');
          slide.setAttribute('inert', '');
        }
      });

      dots.forEach(function (dot, i) {
        var active = i === state.index;
        dot.classList.toggle('is-active', active);
        if (active) {
          dot.setAttribute('aria-current', 'true');
        }
        else {
          dot.removeAttribute('aria-current');
        }
      });

      if (announce && status) {
        var caption = slideCaption(slides[state.index]);
        status.textContent = (state.index + 1) + ' из ' + count + (caption ? ': ' + caption : '');
      }
    }

    if (prev) {
      prev.addEventListener('click', function () {
        show(state.index - 1, true);
      });
    }
    if (next) {
      next.addEventListener('click', function () {
        show(state.index + 1, true);
      });
    }

    dots.forEach(function (dot, i) {
      dot.addEventListener('click', function () {
        show(i, true);
      });
    });

    // Клавиатура: стрелки, Home и End, когда фокус внутри карусели.
    root.addEventListener('keydown', function (event) {
      var target = event.target;
      if (target && (target.closest('input, textarea, select, [contenteditable="true"]'))) {
        return;
      }
      if (event.key === 'ArrowLeft') {
        event.preventDefault();
        show(state.index - 1, true);
      }
      else if (event.key === 'ArrowRight') {
        event.preventDefault();
        show(state.index + 1, true);
      }
      else if (event.key === 'Home') {
        event.preventDefault();
        show(0, true);
      }
      else if (event.key === 'End') {
        event.preventDefault();
        show(slides.length - 1, true);
      }
    });

    // Свайп: только по горизонтали; вертикальный жест остаётся прокруткой.
    viewport.addEventListener('pointerdown', function (event) {
      if (event.pointerType === 'mouse' && event.button !== 0) {
        return;
      }
      state.pointerId = event.pointerId;
      state.startX = event.clientX;
      state.startY = event.clientY;
    });

    viewport.addEventListener('pointerup', function (event) {
      if (state.pointerId === null || event.pointerId !== state.pointerId) {
        return;
      }
      state.pointerId = null;
      var dx = event.clientX - state.startX;
      var dy = event.clientY - state.startY;
      if (Math.abs(dx) >= 40 && Math.abs(dx) > Math.abs(dy)) {
        show(state.index + (dx < 0 ? 1 : -1), true);
      }
    });

    viewport.addEventListener('pointercancel', function () {
      state.pointerId = null;
    });

    show(state.index, false);
  }

  Drupal.behaviors.astroCarousel = {
    attach: function (context) {
      var carousels = context.querySelectorAll ? context.querySelectorAll('[data-ast-carousel]') : [];
      Array.prototype.forEach.call(carousels, initCarousel);
    },
  };
})(Drupal);
