/**
 * @file
 * Виджет прохождения личностного теста «Кто ты из Астровитянки?».
 *
 * Один вопрос на экране, выбор варианта, прогресс-бар. Ответы отправляются
 * на сервер (POST /quiz/{node}/submit), архетип считает сервер: веса
 * вариантов в разметку не попадают. Сервер возвращает результат, баллы и
 * признак сохранения; виджет показывает экран результата.
 *
 * Разметку даёт node--quiz.html.twig, стили — css/quiz.css.
 */
(function (Drupal) {
  'use strict';

  var ERROR_GENERIC = 'Не удалось получить результат. Проверьте соединение и попробуйте ещё раз.';
  var ERROR_NO_ANSWER = 'Сначала выберите вариант ответа.';

  /**
   * Склонение слова «балл» для числа.
   *
   * @param {number} n
   *   Количество баллов.
   *
   * @return {string}
   *   Форма слова.
   */
  function pointsWord(n) {
    var mod10 = n % 10;
    var mod100 = n % 100;
    if (mod10 === 1 && mod100 !== 11) {
      return 'балл';
    }
    if (mod10 >= 2 && mod10 <= 4 && (mod100 < 12 || mod100 > 14)) {
      return 'балла';
    }
    return 'баллов';
  }

  /**
   * Инициализирует один виджет.
   *
   * @param {HTMLElement} root
   *   Корневой элемент [data-astro-quiz].
   */
  function initQuiz(root) {
    var form = root.querySelector('[data-quiz-form]');
    var steps = Array.prototype.slice.call(root.querySelectorAll('[data-quiz-step]'));
    if (!form || steps.length === 0) {
      return;
    }

    var progressWrap = root.querySelector('[data-quiz-progress-wrap]');
    var progress = root.querySelector('[data-quiz-progress]');
    var progressBar = root.querySelector('[data-quiz-progress-bar]');
    var currentLabel = root.querySelector('[data-quiz-current]');
    var totalLabel = root.querySelector('[data-quiz-total-label]');
    var errorEl = root.querySelector('[data-quiz-error]');
    var backButton = root.querySelector('[data-quiz-back]');
    var nextButton = root.querySelector('[data-quiz-next]');
    var resultEl = root.querySelector('[data-quiz-result]');
    var resultTitle = root.querySelector('[data-quiz-result-title]');
    var resultArchetype = root.querySelector('[data-quiz-result-archetype]');
    var resultText = root.querySelector('[data-quiz-result-text]');
    var resultMedia = root.querySelector('[data-quiz-result-media]');
    var resultImage = root.querySelector('[data-quiz-result-image]');
    var resultNote = root.querySelector('[data-quiz-result-note]');
    var resultAuthOnly = root.querySelector('[data-quiz-auth-only]');
    var resultGuestOnly = root.querySelector('[data-quiz-guest-only]');
    var restartButton = root.querySelector('[data-quiz-restart]');
    var loginHint = root.querySelector('[data-quiz-login-hint]');
    var endpoint = (root.dataset.quizEndpoint || '').trim();
    var token = (root.dataset.quizToken || '').trim();
    var total = steps.length;

    // Ответы: индекс вопроса → индекс выбранного варианта (или null).
    var answers = new Array(total).fill(null);
    var index = 0;
    var submitting = false;

    function clearError() {
      if (!errorEl) {
        return;
      }
      errorEl.hidden = true;
      errorEl.textContent = '';
    }

    function showError(message) {
      if (!errorEl) {
        return;
      }
      errorEl.textContent = message;
      errorEl.hidden = false;
    }

    function syncSelected(step) {
      Array.prototype.forEach.call(step.querySelectorAll('.ast-quiz__option'), function (label) {
        var input = label.querySelector('input[data-quiz-radio]');
        label.classList.toggle('is-selected', Boolean(input && input.checked));
      });
    }

    function update() {
      var answered = 0;
      for (var i = 0; i < answers.length; i++) {
        if (answers[i] !== null) {
          answered++;
        }
      }

      steps.forEach(function (step, i) {
        step.hidden = i !== index;
      });

      if (currentLabel) {
        currentLabel.textContent = String(index + 1);
      }
      if (totalLabel) {
        totalLabel.textContent = String(total);
      }

      if (progress) {
        progress.setAttribute('aria-valuenow', String(answered));
        progress.setAttribute('aria-valuetext', 'Отвечено ' + answered + ' из ' + total);
      }
      if (progressBar) {
        var done = index + (answers[index] !== null ? 1 : 0);
        progressBar.style.width = Math.round((done / total) * 100) + '%';
      }

      if (backButton) {
        backButton.hidden = index === 0;
        backButton.disabled = submitting;
      }
      if (nextButton) {
        nextButton.disabled = submitting || answers[index] === null;
        nextButton.textContent = submitting
          ? 'Считаем…'
          : (index === total - 1 ? 'Узнать результат' : 'Далее →');
      }

      form.setAttribute('aria-busy', submitting ? 'true' : 'false');
    }

    function focusQuestion() {
      var legend = steps[index].querySelector('.ast-quiz__question');
      if (legend instanceof HTMLElement) {
        legend.focus();
      }
    }

    function goTo(target) {
      index = Math.max(0, Math.min(total - 1, target));
      clearError();
      update();
      focusQuestion();
    }

    function onRadioChange(event) {
      var input = event.target;
      if (!(input instanceof HTMLInputElement) || !input.matches('input[data-quiz-radio]')) {
        return;
      }
      var step = input.closest('[data-quiz-step]');
      if (!step) {
        return;
      }
      var stepIndex = Number(step.dataset.quizStep);
      if (Number.isNaN(stepIndex)) {
        return;
      }
      answers[stepIndex] = Number(input.value);
      syncSelected(step);
      clearError();
      update();
    }

    function onSubmit(event) {
      event.preventDefault();
      if (submitting || root.classList.contains('ast-quiz--result')) {
        return;
      }

      if (answers[index] === null) {
        showError(ERROR_NO_ANSWER);
        var firstRadio = steps[index].querySelector('input[data-quiz-radio]');
        if (firstRadio instanceof HTMLElement) {
          firstRadio.focus();
        }
        return;
      }

      if (index < total - 1) {
        goTo(index + 1);
        return;
      }

      var missing = answers.indexOf(null);
      if (missing !== -1) {
        goTo(missing);
        showError('Ответьте на все вопросы: остался вопрос ' + (missing + 1) + '.');
        return;
      }

      submitAnswers();
    }

    function submitAnswers() {
      if (submitting) {
        return;
      }
      if (!endpoint) {
        showError(ERROR_GENERIC);
        return;
      }

      submitting = true;
      clearError();
      update();

      var headers = {
        'Content-Type': 'application/json',
        Accept: 'application/json'
      };
      if (token) {
        headers['X-CSRF-Token'] = token;
      }

      fetch(endpoint, {
        method: 'POST',
        credentials: 'same-origin',
        headers: headers,
        body: JSON.stringify({ answers: answers })
      })
        .then(function (response) {
          return response.json().catch(function () {
            return null;
          }).then(function (data) {
            if (!response.ok || !data || data.error || !data.result) {
              var message = data && data.error ? String(data.error) : ERROR_GENERIC;
              throw new Error(message);
            }
            return data;
          });
        })
        .then(function (data) {
          submitting = false;
          update();
          showResult(data);
        })
        .catch(function (error) {
          submitting = false;
          update();
          var message = ERROR_GENERIC;
          if (error instanceof Error && error.message && !/fetch|network/i.test(error.message)) {
            message = error.message;
          }
          showError(message);
        });
    }

    function showResult(data) {
      var result = data.result || {};
      var loggedIn = Boolean(data.logged_in);
      var points = Number(data.points_awarded) || 0;

      clearError();
      form.hidden = true;
      if (progressWrap) {
        progressWrap.hidden = true;
      }
      if (loginHint) {
        loginHint.hidden = true;
      }
      if (resultEl) {
        resultEl.hidden = false;
      }
      root.classList.add('ast-quiz--result');

      if (resultTitle) {
        resultTitle.textContent = result.title || result.archetype_name || 'Твой результат';
      }
      if (resultArchetype) {
        if (result.archetype) {
          resultArchetype.textContent = 'Архетип ' + String(result.archetype);
          resultArchetype.hidden = false;
        }
        else {
          resultArchetype.hidden = true;
        }
      }
      if (resultText) {
        resultText.innerHTML = typeof result.description === 'string' ? result.description : '';
      }
      if (resultMedia && resultImage) {
        if (result.image && result.image.url) {
          resultImage.src = result.image.url;
          resultImage.alt = result.image.alt || '';
          resultMedia.hidden = false;
        }
        else {
          resultMedia.hidden = true;
          resultImage.removeAttribute('src');
          resultImage.alt = '';
        }
      }

      if (resultNote) {
        var note = '';
        if (loggedIn) {
          if (data.saved) {
            note = points > 0
              ? 'Результат сохранён в профиле. Начислено +' + points + ' ' + pointsWord(points) + '.'
              : 'Результат сохранён в профиле.';
          }
          else {
            note = 'Результат готов, но сохранить его в профиле не удалось. Попробуйте пройти тест ещё раз позже.';
          }
        }
        else {
          note = 'Результат не сохранён: войдите в аккаунт, чтобы получить баллы и сохранить результат в профиле.';
        }
        resultNote.textContent = note;
        resultNote.hidden = note === '';
      }
      if (resultAuthOnly) {
        resultAuthOnly.hidden = !loggedIn;
      }
      if (resultGuestOnly) {
        resultGuestOnly.hidden = loggedIn;
      }

      if (resultTitle instanceof HTMLElement) {
        resultTitle.focus();
      }
    }

    function restart() {
      if (submitting) {
        return;
      }
      answers = new Array(total).fill(null);
      index = 0;
      form.reset();
      Array.prototype.forEach.call(form.querySelectorAll('.ast-quiz__option'), function (label) {
        label.classList.remove('is-selected');
      });
      clearError();

      root.classList.remove('ast-quiz--result');
      form.hidden = false;
      if (progressWrap) {
        progressWrap.hidden = false;
      }
      if (loginHint) {
        loginHint.hidden = false;
      }
      if (resultEl) {
        resultEl.hidden = true;
      }
      if (resultTitle) {
        resultTitle.textContent = '';
      }
      if (resultText) {
        resultText.innerHTML = '';
      }
      if (resultMedia) {
        resultMedia.hidden = true;
      }
      if (resultNote) {
        resultNote.hidden = true;
        resultNote.textContent = '';
      }
      if (resultAuthOnly) {
        resultAuthOnly.hidden = true;
      }
      if (resultGuestOnly) {
        resultGuestOnly.hidden = true;
      }

      update();
      focusQuestion();
    }

    form.addEventListener('submit', onSubmit);
    root.addEventListener('change', onRadioChange);
    if (backButton) {
      backButton.addEventListener('click', function () {
        if (!submitting && index > 0) {
          goTo(index - 1);
        }
      });
    }
    if (restartButton) {
      restartButton.addEventListener('click', restart);
    }

    steps.forEach(function (step) {
      syncSelected(step);
    });
    update();
  }

  Drupal.behaviors.astroQuiz = {
    attach: function (context) {
      var widgets = context.querySelectorAll('[data-astro-quiz]');
      Array.prototype.forEach.call(widgets, function (root) {
        if (root.dataset.astroQuizReady === '1') {
          return;
        }
        root.dataset.astroQuizReady = '1';
        initQuiz(root);
      });
    }
  };
})(Drupal);
