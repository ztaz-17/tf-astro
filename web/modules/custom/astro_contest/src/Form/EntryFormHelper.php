<?php

declare(strict_types=1);

namespace Drupal\astro_contest\Form;

use Drupal\Component\Utility\Html;
use Drupal\Component\Utility\UrlHelper;
use Drupal\Core\Entity\EntityFormInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\Url;
use Drupal\astro_contest\Service\ContestManager;
use Drupal\file\FileInterface;
use Drupal\node\NodeInterface;

/**
 * Форма заявки contest_entry: alter, after_build, валидация, сборка и submit.
 *
 * Что делает форма:
 * - скрывает contest/author/status и служебные поля;
 * - заполняет конкурс (из ?contest, единственного активного или выбора),
 *   автора и статус moderation; при правке автором статус снова moderation;
 * - ограничивает номинации и возраст категориями конкурса;
 * - проверяет описание (1..entry_max_length), файл (PDF/JPG/PNG/WebP до
 *   entry_max_file_mb) или ссылку (хотя бы одно), обязательные чекбоксы,
 *   лимит работ на конкурс (entry_limit_per_contest) и открытость приёма;
 * - специальную номинацию и причину отклонения видит только модератор.
 */
final class EntryFormHelper {

  /**
   * Допустимые расширения файла работы.
   */
  private const EXTENSIONS = ['pdf', 'jpg', 'jpeg', 'png', 'webp'];

  /**
   * Alter формы добавления/редактирования заявки.
   */
  public static function alter(array &$form, FormStateInterface $form_state, NodeInterface $node): void {
    $manager = self::manager();
    $account = \Drupal::currentUser();
    $isNew = $node->isNew();
    $isModerator = $manager->isModerator($account);
    $settings = $manager->settings();
    $maxLength = (int) $settings['entry_max_length'];
    $maxBytes = (int) $settings['entry_max_file_mb'] * 1024 * 1024;

    $form_state->set('astro_contest_is_new', $isNew);
    $form_state->set('astro_contest_is_moderator', $isModerator);
    $form_state->set('astro_contest_original_status', $manager->entryStatus($node));

    $form['#attributes']['class'][] = 'ast-entry-form';
    $form['#attributes']['class'][] = 'ast-card';
    $form['#attributes']['data-astro-entry-form'] = 'true';
    $form['#attributes']['data-astro-entry-max'] = (string) $maxLength;
    $form['#attributes']['data-astro-file-max'] = (string) $maxBytes;
    $form['#attached']['library'][] = 'astro_contest/contest';
    $form['#cache']['max-age'] = 0;

    // 1. Конкурс: из ?contest, единственного активного или выбор из активных.
    $contest = NULL;
    $requestedContest = 0;
    if ($isNew) {
      $requestedContest = (int) \Drupal::request()->query->get('contest', 0);
      if ($requestedContest > 0) {
        $contest = $manager->loadContest($requestedContest);
      }
      if ($contest === NULL) {
        $active = $manager->activeContests();
        if (count($active) === 1) {
          $contest = reset($active);
        }
        elseif ($requestedContest <= 0) {
          $options = [];
          foreach ($active as $activeContest) {
            $options[(string) $activeContest->id()] = (string) $activeContest->label();
          }
          $form['field_contest'] = ['#type' => 'container', '#tree' => TRUE];
          $form['field_contest'][0]['target_id'] = [
            '#type' => 'select',
            '#title' => 'Конкурс',
            '#options' => $options,
            '#empty_option' => $options === [] ? 'Сейчас нет конкурсов с открытым приёмом' : 'Выберите конкурс',
            '#required' => TRUE,
            '#required_error' => 'Выберите конкурс.',
            '#default_value' => (string) ($form_state->getValue(['field_contest', 0, 'target_id']) ?? ''),
            '#attributes' => ['class' => ['ast-select']],
            '#wrapper_attributes' => ['class' => ['ast-field']],
          ];
        }
      }
    }
    else {
      $contest = $manager->entryContest($node);
    }

    $contestId = $contest ? (int) $contest->id() : 0;
    if ($isNew && $contestId > 0) {
      $form['field_contest'] = ['#type' => 'container', '#tree' => TRUE];
      $form['field_contest'][0]['target_id'] = ['#type' => 'hidden', '#value' => (string) $contestId];
      $node->set('field_contest', ['target_id' => $contestId]);
    }
    elseif (!$isNew && isset($form['field_contest'])) {
      $form['field_contest']['#access'] = FALSE;
    }
    $form_state->set('astro_contest_id', $contestId);

    if ($isNew) {
      if ($node->hasField('field_user_author')) {
        $node->set('field_user_author', ['target_id' => (int) $account->id()]);
      }
      if ($node->hasField('field_entry_status')) {
        $node->set('field_entry_status', 'moderation');
      }
      $node->setPublished(TRUE);
    }

    // 2. Служебные поля скрываем.
    foreach ([
      'uid', 'created', 'changed', 'path', 'status', 'langcode', 'promote', 'sticky',
      'revision', 'revision_log', 'menu', 'advanced', 'comment',
      'field_entry_status', 'field_user_author', 'field_comments',
    ] as $key) {
      if (isset($form[$key])) {
        $form[$key]['#access'] = FALSE;
      }
    }

    // Спецноминация и причина отклонения - только модератору/редактору.
    foreach (['field_special_nomination', 'field_reject_reason'] as $key) {
      if (isset($form[$key]) && !$isModerator) {
        $form[$key]['#access'] = FALSE;
      }
    }

    // 3. Заголовок.
    if (isset($form['title']['widget'][0]['value']) && is_array($form['title']['widget'][0]['value'])) {
      $title = &$form['title']['widget'][0]['value'];
      $title['#title'] = 'Название работы';
      $title['#required'] = TRUE;
      $title['#required_error'] = 'Напишите название работы.';
      $title['#placeholder'] = 'Например: «Дом на орбите Сатурна»';
      $title['#description'] = 'Короткое имя работы: его увидят на странице конкурса и в итогах.';
      $title['#attributes']['class'][] = 'ast-input';
      $title['#wrapper_attributes']['class'][] = 'ast-field';
      unset($title);
    }
    if (isset($form['title'])) {
      $form['title']['#weight'] = -20;
    }

    // 4. Номинация: только номинации этого конкурса, обычный select.
    $nominationOptions = [];
    if ($contest) {
      foreach ($manager->contestNominations($contest) as $tid => $term) {
        $nominationOptions[(string) $tid] = (string) $term->label();
      }
    }
    $nominationValue = (string) ($form_state->getValue(['field_nomination', 0, 'target_id']) ?? '');
    if ($nominationValue === '' && $node->hasField('field_nomination')) {
      $nominationValue = (string) ($node->get('field_nomination')->target_id ?? '');
    }
    if (isset($form['field_nomination']['widget'][0]['target_id'])) {
      $form['field_nomination']['widget'][0]['target_id'] = [
        '#type' => 'select',
        '#title' => 'Номинация',
        '#options' => $nominationOptions,
        '#empty_option' => $nominationOptions === [] ? 'Номинации не заданы' : 'Выберите номинацию',
        '#required' => TRUE,
        '#required_error' => 'Выберите номинацию из списка конкурса.',
        '#default_value' => $nominationValue,
        '#parents' => ['field_nomination', 0, 'target_id'],
        '#attributes' => ['class' => ['ast-select']],
        '#wrapper_attributes' => ['class' => ['ast-field']],
      ];
      $form['field_nomination']['widget']['#required'] = FALSE;
      $form['field_nomination']['widget']['#title'] = 'Номинация';
      $form['field_nomination']['widget']['#description'] = 'Выберите номинацию конкурса.';
    }
    if (isset($form['field_nomination'])) {
      $form['field_nomination']['#weight'] = -10;
    }

    // 5. Возрастная категория: только категории конкурса.
    $ageOptions = [];
    if ($contest) {
      foreach ($manager->contestAgeCategories($contest) as $tid => $term) {
        $ageOptions[(string) $tid] = (string) $term->label();
      }
    }
    $ageValue = (string) ($form_state->getValue(['field_age_category', 0, 'target_id']) ?? '');
    if ($ageValue === '' && $node->hasField('field_age_category')) {
      $ageValue = (string) ($node->get('field_age_category')->target_id ?? '');
    }
    if (isset($form['field_age_category']['widget'][0]['target_id'])) {
      $form['field_age_category']['widget'][0]['target_id'] = [
        '#type' => 'select',
        '#title' => 'Возрастная категория',
        '#options' => $ageOptions,
        '#empty_option' => $ageOptions === [] ? 'Категории не заданы' : 'Выберите возрастную категорию',
        '#required' => TRUE,
        '#required_error' => 'Выберите возрастную категорию.',
        '#default_value' => $ageValue,
        '#parents' => ['field_age_category', 0, 'target_id'],
        '#attributes' => ['class' => ['ast-select']],
        '#wrapper_attributes' => ['class' => ['ast-field']],
      ];
      $form['field_age_category']['widget']['#required'] = FALSE;
      $form['field_age_category']['widget']['#title'] = 'Возрастная категория';
      $form['field_age_category']['widget']['#description'] = 'Выберите категорию конкурса.';
    }
    if (isset($form['field_age_category'])) {
      $form['field_age_category']['#weight'] = -5;
    }

    // 6. Описание: до entry_max_length знаков.
    if (isset($form['field_description']['widget'][0]['value']) && is_array($form['field_description']['widget'][0]['value'])) {
      $description = &$form['field_description']['widget'][0]['value'];
      $description['#title'] = 'Описание работы';
      $description['#required'] = TRUE;
      $description['#required_error'] = 'Опишите работу: расскажите о замысле и о том, что важно знать читателю и жюри.';
      $description['#rows'] = 8;
      $description['#placeholder'] = 'Расскажите о работе: замысел, сюжет, что важно знать читателю и жюри.';
      $description['#description'] = 'От 1 до ' . number_format($maxLength, 0, ',', ' ') . ' знаков.';
      $description['#attributes']['class'][] = 'ast-textarea';
      $description['#attributes']['data-astro-entry-description'] = 'true';
      $description['#attributes']['data-max'] = (string) $maxLength;
      $description['#wrapper_attributes']['class'][] = 'ast-field';
      unset($description);
    }
    if (isset($form['field_description'])) {
      $form['field_description']['#weight'] = 0;
    }

    // 7. Файл: PDF/JPG/PNG/WebP до entry_max_file_mb, один файл.
    if (isset($form['field_file']['widget'][0]) && is_array($form['field_file']['widget'][0])) {
      $fileWidget = &$form['field_file']['widget'][0];
      $validators = is_array($fileWidget['#upload_validators'] ?? NULL) ? $fileWidget['#upload_validators'] : [];
      $validators['FileSizeLimit'] = ['fileLimit' => $maxBytes];
      $validators['FileExtension'] = ['extensions' => implode(' ', self::EXTENSIONS)];
      $fileWidget['#upload_validators'] = $validators;
      $fileWidget['#title'] = 'Файл работы';
      $fileWidget['#description'] = 'PDF, JPG, PNG или WebP, до ' . (int) $settings['entry_max_file_mb'] . ' МБ. Один файл.';
      unset($fileWidget);
    }
    if (isset($form['field_file'])) {
      $form['field_file']['#weight'] = 10;
    }

    // 8. Внешняя ссылка: простое поле URL вместо автокомплита (link_type generic).
    if (isset($form['field_link']['widget'][0]['uri']) && is_array($form['field_link']['widget'][0]['uri'])) {
      $originalUri = $form['field_link']['widget'][0]['uri'];
      $validate = $originalUri['#element_validate'] ?? NULL;
      $defaultUri = (string) ($originalUri['#default_value'] ?? $originalUri['#value'] ?? '');
      if ($defaultUri === '' && $node->hasField('field_link') && !$node->get('field_link')->isEmpty()) {
        $linkData = $manager->entryLinkData($node);
        $defaultUri = $linkData['url'] ?? '';
      }
      $uriElement = [
        '#type' => 'url',
        '#title' => 'Ссылка на работу',
        '#placeholder' => 'https://...',
        '#description' => 'Если работа опубликована на внешнем ресурсе, укажите ссылку. Файл или ссылка - хотя бы одно.',
        '#maxlength' => 2048,
        '#default_value' => $defaultUri,
        '#parents' => ['field_link', 0, 'uri'],
        '#attributes' => [
          'class' => ['ast-input'],
          'placeholder' => 'https://...',
          'inputmode' => 'url',
        ],
        '#wrapper_attributes' => ['class' => ['ast-field']],
        '#link_type' => $originalUri['#link_type'] ?? 17,
      ];
      if ($validate !== NULL) {
        $uriElement['#element_validate'] = $validate;
      }
      $form['field_link']['widget'][0]['uri'] = $uriElement;
      if (isset($form['field_link']['widget'][0]['title'])) {
        $form['field_link']['widget'][0]['title']['#access'] = FALSE;
      }
      $form['field_link']['widget'][0]['#title'] = 'Ссылка на работу';
      $form['field_link']['widget'][0]['#description'] = '';
    }
    if (isset($form['field_link'])) {
      $form['field_link']['#weight'] = 20;
    }

    // 9. Чекбоксы подтверждений (обязательные, проверяем сами).
    $authorKey = self::checkboxElement($form, $node, 'field_entry_author_confirm', 'astro_contest_author_confirm', 'Подтверждаю, что работа выполнена мной', 'Работа создана лично мной: чужие тексты, изображения и материалы не выдаю за свои.', 30);
    $consentKey = self::checkboxElement($form, $node, 'field_entry_consent', 'astro_contest_consent', 'Согласен(на) с правилами конкурса и обработкой персональных данных', 'Я прочитал(а) <a href="' . Html::escape(self::rulesUrl()) . '" target="_blank" rel="noopener noreferrer">правила конкурса</a> и согласен(на) на обработку персональных данных.', 31);
    $form_state->set('astro_contest_author_key', $authorKey);
    $form_state->set('astro_contest_consent_key', $consentKey);
    $form_state->set('astro_contest_author_is_field', $authorKey === 'field_entry_author_confirm');
    $form_state->set('astro_contest_consent_is_field', $consentKey === 'field_entry_consent');

    // 10. Спецноминация и причина отклонения для модератора.
    if ($isModerator) {
      if (isset($form['field_special_nomination']['widget'][0]['value']) && is_array($form['field_special_nomination']['widget'][0]['value'])) {
        $special = &$form['field_special_nomination']['widget'][0]['value'];
        $special['#title'] = 'Специальная номинация';
        $special['#description'] = 'Необязательно. Например: «Приз читательских симпатий». Показывается бейджем на работе и в итогах.';
        $special['#placeholder'] = 'Название спецноминации';
        $special['#attributes']['class'][] = 'ast-input';
        $special['#wrapper_attributes']['class'][] = 'ast-field';
        unset($special);
      }
      if (isset($form['field_special_nomination'])) {
        $form['field_special_nomination']['#weight'] = 40;
      }
      if (isset($form['field_reject_reason']['widget'][0]['value']) && is_array($form['field_reject_reason']['widget'][0]['value'])) {
        $reason = &$form['field_reject_reason']['widget'][0]['value'];
        $reason['#title'] = 'Причина отклонения или дисквалификации';
        $reason['#description'] = 'Видна автору в «Моих заявках» и на странице работы. Обычно заполняется в очереди заявок.';
        $reason['#rows'] = 3;
        $reason['#attributes']['class'][] = 'ast-textarea';
        $reason['#wrapper_attributes']['class'][] = 'ast-field';
        unset($reason);
      }
      if (isset($form['field_reject_reason'])) {
        $form['field_reject_reason']['#weight'] = 50;
      }
    }

    // 11. Кнопки и отмена.
    if (isset($form['actions']['preview'])) {
      $form['actions']['preview']['#access'] = FALSE;
    }
    if (isset($form['actions']['submit']) && is_array($form['actions']['submit'])) {
      $form['actions']['submit']['#value'] = $isNew ? 'Отправить заявку' : 'Сохранить изменения';
      $form['actions']['submit']['#button_type'] = 'primary';
      $form['actions']['submit']['#attributes']['class'][] = 'ast-btn';
      $form['actions']['submit']['#attributes']['class'][] = 'ast-btn--primary';
      $form['actions']['submit']['#submit'][] = [self::class, 'submit'];
    }
    if (isset($form['actions']['delete']) && is_array($form['actions']['delete'])) {
      $form['actions']['delete']['#attributes']['class'][] = 'ast-btn';
      $form['actions']['delete']['#attributes']['class'][] = 'ast-btn--danger';
    }
    if (isset($form['actions']) && is_array($form['actions'])) {
      try {
        $cancelUrlObject = $isNew ? Url::fromRoute('astro_contest.my') : $node->toUrl('canonical');
      }
      catch (\Throwable) {
        $cancelUrlObject = Url::fromUserInput('/contests');
      }
      $form['actions']['cancel'] = [
        '#type' => 'link',
        '#title' => 'Отмена',
        '#url' => $cancelUrlObject,
        '#weight' => 30,
        '#attributes' => ['class' => ['ast-btn', 'ast-btn--ghost']],
      ];
      $form['actions']['#weight'] = 100;
      $form['actions']['#attributes']['class'][] = 'ast-entry-form__actions';
    }

    // 12. Заголовок, контекст конкурса и уведомления над формой.
    $form['#prefix'] = self::headerMarkup($manager, $node, $contest, $isNew, $isModerator, $account);
    $form['#suffix'] = '</div>';

    $form['#validate'][] = [self::class, 'validate'];
    $form['#after_build'][] = [self::class, 'afterBuild'];
    $form['#entity_builders'][] = [self::class, 'buildEntity'];
  }

  /**
   * After-build: порядок полей и атрибуты виджетов после #process.
   */
  public static function afterBuild(array $form, FormStateInterface $form_state): array {
    $manager = self::manager();
    $settings = $manager->settings();
    $maxLength = (int) $settings['entry_max_length'];
    $maxMb = (int) $settings['entry_max_file_mb'];

    $weights = [
      'field_contest' => -30,
      'title' => -20,
      'field_nomination' => -10,
      'field_age_category' => -5,
      'field_description' => 0,
      'field_file' => 10,
      'field_link' => 20,
      'field_entry_author_confirm' => 30,
      'field_entry_consent' => 31,
      'astro_contest_author_confirm' => 30,
      'astro_contest_consent' => 31,
      'field_special_nomination' => 40,
      'field_reject_reason' => 50,
      'actions' => 100,
    ];
    foreach ($weights as $key => $weight) {
      if (isset($form[$key])) {
        $form[$key]['#weight'] = $weight;
      }
    }

    // Описание: text_format после #process возвращает свои подписи и строки,
    // поэтому финальные правки делаем здесь, а не только в alter.
    if (isset($form['field_description']['widget'][0]) && is_array($form['field_description']['widget'][0])) {
      $descriptionWidget = &$form['field_description']['widget'][0];
      $descriptionWidget['#title'] = 'Описание работы';
      $descriptionWidget['#description'] = 'От 1 до ' . number_format($maxLength, 0, ',', ' ') . ' знаков.';
      $descriptionWidget['#rows'] = 8;
      $descriptionWidget['#placeholder'] = 'Расскажите о работе: замысел, сюжет, что важно знать читателю и жюри.';
      if (isset($descriptionWidget['value']) && is_array($descriptionWidget['value'])) {
        $descriptionValue = &$descriptionWidget['value'];
        $descriptionValue['#title'] = 'Описание работы';
        $descriptionValue['#description'] = 'От 1 до ' . number_format($maxLength, 0, ',', ' ') . ' знаков.';
        $descriptionValue['#rows'] = 8;
        $descriptionValue['#placeholder'] = 'Расскажите о работе: замысел, сюжет, что важно знать читателю и жюри.';
        $descriptionValue['#attributes']['class'][] = 'ast-textarea';
        $descriptionValue['#attributes']['placeholder'] = 'Расскажите о работе: замысел, сюжет, что важно знать читателю и жюри.';
        $descriptionValue['#attributes']['data-astro-entry-description'] = 'true';
        $descriptionValue['#attributes']['data-max'] = (string) $maxLength;
        $descriptionValue['#wrapper_attributes']['class'][] = 'ast-field';
        unset($descriptionValue);
      }
      unset($descriptionWidget);
    }
    if (isset($form['field_description'])) {
      $form['field_description']['#suffix'] = '<div class="ast-entry-form__counter" data-astro-entry-counter aria-live="polite">0 / ' . number_format($maxLength, 0, ',', ' ') . '</div>';
    }

    // Файл: accept и подписи после создания input загрузки.
    if (isset($form['field_file']['widget'][0])) {
      if (isset($form['field_file']['widget'][0]['upload']) && is_array($form['field_file']['widget'][0]['upload'])) {
        $upload = &$form['field_file']['widget'][0]['upload'];
        $upload['#attributes']['accept'] = '.pdf,image/jpeg,image/png,image/webp';
        $upload['#attributes']['class'][] = 'ast-input';
        $upload['#attributes']['class'][] = 'ast-entry-form__file';
        $upload['#description'] = 'PDF, JPG, PNG или WebP, до ' . $maxMb . ' МБ. Один файл.';
        unset($upload);
      }
      $form['field_file']['widget'][0]['#description'] = 'PDF, JPG, PNG или WebP, до ' . $maxMb . ' МБ. Один файл.';
    }
    if (isset($form['field_file'])) {
      $form['field_file']['#title'] = 'Файл работы';
      $form['field_file']['#description'] = 'PDF, JPG, PNG или WebP, до ' . $maxMb . ' МБ. Один файл.';
      $form['field_file']['#suffix'] = '<p class="ast-field__error ast-entry-form__file-error" data-astro-file-error role="alert" hidden></p>';
    }

    // Ссылка: подпись.
    if (isset($form['field_link'])) {
      $form['field_link']['#title'] = 'Ссылка на работу';
      $form['field_link']['#description'] = '';
    }

    return $form;
  }

  /**
   * Валидация заявки.
   */
  public static function validate(array &$form, FormStateInterface $form_state): void {
    $object = $form_state->getFormObject();
    if (!$object instanceof EntityFormInterface) {
      return;
    }
    $node = $object->getEntity();
    if (!$node instanceof NodeInterface || $node->bundle() !== ContestManager::BUNDLE_ENTRY) {
      return;
    }
    $manager = self::manager();
    $settings = $manager->settings();
    $account = \Drupal::currentUser();
    $isNew = (bool) $form_state->get('astro_contest_is_new');
    $isModerator = (bool) $form_state->get('astro_contest_is_moderator');

    // 1. Конкурс.
    $contest = NULL;
    $contestId = 0;
    if ($isNew) {
      $submittedContest = $form_state->getValue(['field_contest', 0, 'target_id']);
      $contestId = is_scalar($submittedContest) ? (int) $submittedContest : 0;
      if ($contestId <= 0) {
        $contestId = (int) $form_state->get('astro_contest_id');
      }
      $contest = $manager->loadContest($contestId);
      $contestType = $form['field_contest'][0]['target_id']['#type'] ?? 'hidden';
      $contestKey = $contestType === 'select' ? 'field_contest][0][target_id' : '';
      if (!$contest || $contestId <= 0) {
        $form_state->setErrorByName($contestKey, $contestKey !== '' ? 'Выберите конкурс.' : 'Конкурс не найден. Обновите страницу и попробуйте снова.');
      }
      else {
        $accepting = $manager->entryAccepting($contest);
        if (!$accepting['open']) {
          $form_state->setErrorByName($contestKey, $accepting['message']);
        }
        else {
          $limit = (int) $settings['entry_limit_per_contest'];
          $uid = (int) $account->id();
          if ($limit > 0 && $uid > 0 && $manager->countUserEntries($contestId, $uid) >= $limit) {
            $form_state->setErrorByName('', str_replace(
              ['@limit', '@count'],
              [(string) $limit, (string) $manager->countUserEntries($contestId, $uid)],
              'На этот конкурс от одного участника можно отправить не больше @limit работ. Вы уже отправили @count.'
            ));
          }
        }
      }
      $form_state->set('astro_contest_id', $contestId);
    }
    else {
      $contest = $manager->entryContest($node);
      $contestId = $contest ? (int) $contest->id() : 0;
      if (!$contest) {
        $form_state->setErrorByName('', 'Конкурс работы не найден. Обратитесь к модератору.');
      }
    }

    // 2. Заголовок.
    $title = trim((string) $form_state->getValue(['title', 0, 'value']));
    if ($title === '') {
      $form_state->setErrorByName('title', 'Напишите название работы.');
    }

    // 3. Описание: 1..entry_max_length знаков (считаем видимый текст).
    $rawDescription = (string) $form_state->getValue(['field_description', 0, 'value']);
    $plainDescription = $manager->plainText($rawDescription);
    $maxLength = (int) $settings['entry_max_length'];
    $length = mb_strlen($plainDescription, 'UTF-8');
    if ($length === 0) {
      $form_state->setErrorByName('field_description', 'Опишите работу: расскажите о замысле и о том, что важно знать читателю и жюри.');
    }
    elseif ($length > $maxLength) {
      $form_state->setErrorByName('field_description', str_replace(
        ['@max', '@now'],
        [number_format($maxLength, 0, ',', ' '), number_format($length, 0, ',', ' ')],
        'Описание слишком длинное: не больше @max знаков. Сейчас @now.'
      ));
    }

    // 4. Номинация и возраст: только значения конкурса.
    // Пустой select отсекает штатная проверка #required с нашим
    // #required_error; здесь ловим только подмену значения не из конкурса.
    $nominations = $contest ? $manager->contestNominations($contest) : [];
    $nominationId = self::targetId($form_state->getValue(['field_nomination', 0, 'target_id']));
    if ($nominationId > 0 && $contest && !isset($nominations[$nominationId])) {
      $form_state->setErrorByName('field_nomination', 'Выберите номинацию из списка этого конкурса.');
    }
    elseif ($nominationId <= 0 && !isset($form['field_nomination']['widget'][0]['target_id']['#required'])) {
      $form_state->setErrorByName('field_nomination', 'Выберите номинацию.');
    }

    $ages = $contest ? $manager->contestAgeCategories($contest) : [];
    $ageId = self::targetId($form_state->getValue(['field_age_category', 0, 'target_id']));
    if ($ageId > 0 && $contest && !isset($ages[$ageId])) {
      $form_state->setErrorByName('field_age_category', 'Выберите возрастную категорию из списка этого конкурса.');
    }
    elseif ($ageId <= 0 && !isset($form['field_age_category']['widget'][0]['target_id']['#required'])) {
      $form_state->setErrorByName('field_age_category', 'Выберите возрастную категорию.');
    }

    // 5. Файл или ссылка: хотя бы одно; проверяем размер и формат.
    $fids = self::extractFids($form_state);
    $validFile = FALSE;
    $fileError = FALSE;
    $maxBytes = (int) $settings['entry_max_file_mb'] * 1024 * 1024;
    if ($fids !== []) {
      $fileStorage = \Drupal::entityTypeManager()->getStorage('file');
      $loaded = $fileStorage->loadMultiple($fids);
      foreach ($loaded as $file) {
        if (!$file instanceof FileInterface) {
          continue;
        }
        $name = (string) $file->getFilename();
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($extension, self::EXTENSIONS, TRUE)) {
          $form_state->setErrorByName('field_file', 'Формат файла не поддерживается. Нужен PDF, JPG, PNG или WebP.');
          $fileError = TRUE;
          continue;
        }
        if ((int) $file->getSize() > $maxBytes) {
          $form_state->setErrorByName('field_file', str_replace('@mb', (string) $settings['entry_max_file_mb'], 'Файл больше @mb МБ. Уменьшите размер файла и загрузите снова.'));
          $fileError = TRUE;
          continue;
        }
        $validFile = TRUE;
      }
      if ($loaded === [] && !$fileError) {
        $form_state->setErrorByName('field_file', 'Файл не найден. Загрузите его ещё раз.');
        $fileError = TRUE;
      }
    }

    $linkUri = $form_state->getValue(['field_link', 0, 'uri']);
    if (is_array($linkUri)) {
      $linkUri = $linkUri['uri'] ?? '';
    }
    $linkUri = trim((string) $linkUri);
    $hasLink = $linkUri !== '';
    if ($hasLink) {
      $scheme = strtolower((string) parse_url($linkUri, PHP_URL_SCHEME));
      if (!in_array($scheme, ['http', 'https'], TRUE) || !UrlHelper::isValid($linkUri, TRUE)) {
        $form_state->setErrorByName('field_link', 'Укажите корректную ссылку, начинающуюся с http:// или https://.');
        $hasLink = FALSE;
      }
    }
    if (!$validFile && !$hasLink && !$fileError && $linkUri === '') {
      $form_state->setErrorByName('field_file', 'Прикрепите файл или укажите ссылку.');
    }

    // 6. Обязательные подтверждения.
    self::validateCheckbox($form, $form_state, 'astro_contest_author_key', 'astro_contest_author_is_field', 'Подтвердите, что работа выполнена вами.');
    self::validateCheckbox($form, $form_state, 'astro_contest_consent_key', 'astro_contest_consent_is_field', 'Подтвердите согласие с правилами конкурса и обработкой персональных данных.');

    // 7. Поля модератора: длина.
    if ($isModerator) {
      $special = trim((string) $form_state->getValue(['field_special_nomination', 0, 'value']));
      if (mb_strlen($special, 'UTF-8') > 255) {
        $form_state->setErrorByName('field_special_nomination', 'Название спецноминации слишком длинное: не больше 255 знаков.');
      }
      $reason = trim((string) $form_state->getValue(['field_reject_reason', 0, 'value']));
      if (mb_strlen($reason, 'UTF-8') > 1000) {
        $form_state->setErrorByName('field_reject_reason', 'Причина слишком длинная: не больше 1000 знаков.');
      }
    }
  }

  /**
   * Сборка сущности перед сохранением: служебные поля и статусы.
   */
  public static function buildEntity(string $entityTypeId, NodeInterface $entity, array $form, FormStateInterface $form_state): void {
    $manager = self::manager();
    $account = \Drupal::currentUser();
    $isNew = (bool) $form_state->get('astro_contest_is_new');
    $isModerator = (bool) $form_state->get('astro_contest_is_moderator');
    $originalStatus = (string) $form_state->get('astro_contest_original_status');

    if ($isNew) {
      $contestId = (int) $form_state->get('astro_contest_id');
      if ($contestId > 0 && $entity->hasField('field_contest')) {
        $entity->set('field_contest', ['target_id' => $contestId]);
      }
      if ($entity->hasField('field_user_author')) {
        $entity->set('field_user_author', ['target_id' => (int) $account->id()]);
      }
      if ($entity->hasField('field_entry_status')) {
        $entity->set('field_entry_status', 'moderation');
      }
      $entity->setPublished(TRUE);
    }
    else {
      $contest = $manager->entryContest($entity);
      if ($contest && $entity->hasField('field_contest')) {
        $entity->set('field_contest', ['target_id' => (int) $contest->id()]);
      }
      if ($entity->hasField('field_user_author') && $entity->get('field_user_author')->isEmpty()) {
        $entity->set('field_user_author', ['target_id' => (int) $entity->getOwnerId()]);
      }
      if ($entity->hasField('field_entry_status')) {
        if (!$isModerator) {
          $entity->set('field_entry_status', 'moderation');
          if ($originalStatus === 'rejected' && $entity->hasField('field_reject_reason')) {
            $entity->set('field_reject_reason', '');
          }
          $entity->setPublished(TRUE);
        }
        else {
          // Модератор статус не сбрасывает.
          if ($originalStatus !== '' && $entity->get('field_entry_status')->value === '') {
            $entity->set('field_entry_status', $originalStatus);
          }
        }
      }
    }

    // Если чекбоксы были запасными (поля нет на стенде), сохраняем значение.
    if ($entity->hasField('field_entry_author_confirm') && !(bool) $form_state->get('astro_contest_author_is_field')) {
      $entity->set('field_entry_author_confirm', ['value' => (int) ((bool) $form_state->get('astro_contest_author_confirm_value'))]);
    }
    if ($entity->hasField('field_entry_consent') && !(bool) $form_state->get('astro_contest_consent_is_field')) {
      $entity->set('field_entry_consent', ['value' => (int) ((bool) $form_state->get('astro_contest_consent_value'))]);
    }
  }

  /**
   * Submit: свои сообщения вместо стандартных.
   */
  public static function submit(array &$form, FormStateInterface $form_state): void {
    if ($form_state->isRebuilding()) {
      return;
    }
    $object = $form_state->getFormObject();
    if (!$object instanceof EntityFormInterface) {
      return;
    }
    $node = $object->getEntity();
    if (!$node instanceof NodeInterface || $node->bundle() !== ContestManager::BUNDLE_ENTRY) {
      return;
    }
    $isNew = (bool) $form_state->get('astro_contest_is_new');
    $isModerator = (bool) $form_state->get('astro_contest_is_moderator');
    $messenger = \Drupal::messenger();
    $messenger->deleteByType('status');
    if ($isNew) {
      $messenger->addStatus('Заявка отправлена на модерацию. Статус и причина отказа будут видны в разделе «Мои заявки».');
    }
    elseif (!$isModerator) {
      $messenger->addStatus('Изменения сохранены. Заявка отправлена на модерацию.');
    }
    else {
      $messenger->addStatus('Заявка обновлена.');
    }
  }

  /**
   * Проверяет чекбокс и при запасном элементе убирает его из значений формы.
   */
  private static function validateCheckbox(array &$form, FormStateInterface $form_state, string $keyName, string $isFieldName, string $message): void {
    $key = (string) $form_state->get($keyName);
    if ($key === '') {
      return;
    }
    $value = $form_state->getValue($key);
    if (is_array($value)) {
      $value = $value['value'] ?? reset($value);
    }
    $checked = !empty($value);
    $isField = (bool) $form_state->get($isFieldName);
    if (!$checked) {
      $form_state->setErrorByName($key, $message);
    }
    if (!$isField) {
      $form_state->set($keyName === 'astro_contest_author_key' ? 'astro_contest_author_confirm_value' : 'astro_contest_consent_value', $checked ? 1 : 0);
      $form_state->unsetValue($key);
    }
  }

  /**
   * Добавляет чекбокс подтверждения: штатный виджет поля или запасной элемент.
   *
   * @return string
   *   Ключ элемента в значениях формы.
   */
  private static function checkboxElement(array &$form, NodeInterface $node, string $fieldName, string $fallbackName, string $title, string $description, int $weight): string {
    $titleMarkup = Markup::create(Html::escape($title));
    $descriptionMarkup = Markup::create($description);
    $exists = $node->hasField($fieldName) && isset($form[$fieldName]);
    if ($exists && isset($form[$fieldName]['widget']['value'])) {
      $element = &$form[$fieldName]['widget']['value'];
      $element['#title'] = $titleMarkup;
      $element['#description'] = $descriptionMarkup;
      $element['#attributes']['class'][] = 'ast-checkbox';
      $element['#wrapper_attributes']['class'][] = 'ast-field';
      $element['#wrapper_attributes']['class'][] = 'ast-choice';
      unset($element);
      $form[$fieldName]['#weight'] = $weight;
      $form[$fieldName]['#title'] = $titleMarkup;
      $form[$fieldName]['#description'] = $descriptionMarkup;
      $form[$fieldName]['#wrapper_attributes']['class'][] = 'ast-entry-form__check';
      return $fieldName;
    }
    if ($node->hasField($fieldName)) {
      $form[$fieldName] = [
        '#type' => 'checkbox',
        '#title' => $titleMarkup,
        '#description' => $descriptionMarkup,
        '#weight' => $weight,
        '#attributes' => ['class' => ['ast-checkbox']],
        '#wrapper_attributes' => ['class' => ['ast-field', 'ast-choice', 'ast-entry-form__check']],
      ];
      return $fieldName;
    }
    $form[$fallbackName] = [
      '#type' => 'checkbox',
      '#title' => $titleMarkup,
      '#description' => $descriptionMarkup,
      '#weight' => $weight,
      '#attributes' => ['class' => ['ast-checkbox']],
      '#wrapper_attributes' => ['class' => ['ast-field', 'ast-choice', 'ast-entry-form__check']],
    ];
    return $fallbackName;
  }

  /**
   * Собирает шапку страницы и контекст конкурса над формой.
   */
  private static function headerMarkup(ContestManager $manager, NodeInterface $node, ?NodeInterface $contest, bool $isNew, bool $isModerator, $account): string {
    $headTitle = $isNew ? 'Подать заявку' : 'Редактировать заявку';
    $lead = $isNew
      ? 'Опишите работу, прикрепите файл или ссылку и подтвердите авторство. После отправки заявка попадёт на модерацию.'
      : 'Исправьте работу и сохраните: заявка снова уйдёт на модерацию, если вы не модератор.';

    $html = '<div class="ast-entry-form-page">';
    $html .= '<header class="ast-entry-form__head">';
    $html .= '<p class="ast-eyebrow ast-eyebrow--dot">Конкурс</p>';
    $html .= '<h1>' . Html::escape($headTitle) . '</h1>';
    $html .= '<p class="ast-lead">' . Html::escape($lead) . '</p>';
    $html .= '</header>';

    if ($contest instanceof NodeInterface) {
      $accepting = $manager->entryAccepting($contest);
      $deadline = $manager->dateRange($contest, 'field_deadline');
      $rulesUrl = '';
      try {
        $rulesUrl = Url::fromUserInput('/rules')->toString();
      }
      catch (\Throwable) {
        $rulesUrl = '/rules';
      }
      $html .= '<div class="ast-entry-form__contest ast-card"><div class="ast-card__body">';
      $html .= '<p class="ast-eyebrow">' . Html::escape('Заявка на конкурс') . '</p>';
      $html .= '<p class="ast-entry-form__contest-title"><a href="' . Html::escape($manager->contestUrl($contest)) . '">' . Html::escape((string) $contest->label()) . '</a></p>';
      if ($deadline['label'] !== '') {
        $html .= '<p class="ast-entry-form__contest-meta">Приём работ: ' . Html::escape($deadline['label']) . '</p>';
      }
      $html .= '<p class="ast-entry-form__contest-meta">' . Html::escape($accepting['message']) . ' <a href="' . Html::escape($rulesUrl) . '" target="_blank" rel="noopener noreferrer">Правила конкурса</a></p>';
      $html .= '</div></div>';
    }
    elseif ($isNew && $manager->activeContests() === []) {
      $html .= '<div class="ast-entry-form__closed ast-contest__notice ast-contest__notice--info" role="status">' . Html::escape('Сейчас нет конкурсов с открытым приёмом работ. Загляните в раздел «Конкурсы» позже.') . '</div>';
    }

    if ($isNew && $contest instanceof NodeInterface) {
      $accepting = $manager->entryAccepting($contest);
      if (!$accepting['open']) {
        $html .= '<div class="ast-entry-form__closed ast-contest__notice ast-contest__notice--info" role="status">' . Html::escape($accepting['message']) . '</div>';
      }
      $settings = $manager->settings();
      $limit = (int) $settings['entry_limit_per_contest'];
      $uid = (int) $account->id();
      if ($accepting['open'] && $limit > 0 && $uid > 0) {
        $count = $manager->countUserEntries((int) $contest->id(), $uid);
        if ($count >= $limit) {
          $html .= '<div class="ast-entry-form__closed ast-contest__notice ast-contest__notice--danger" role="alert">'
            . Html::escape(str_replace(
              ['@limit', '@count'],
              [(string) $limit, (string) $count],
              'Вы уже отправили на этот конкурс @count работ. Лимит - @limit работ от одного участника: новую заявку отправить не получится.'
            )) . '</div>';
        }
      }
    }

    return $html;
  }

  /**
   * Правила конкурса: /rules.
   */
  private static function rulesUrl(): string {
    try {
      return Url::fromUserInput('/rules')->toString();
    }
    catch (\Throwable) {
      return '/rules';
    }
  }

  /**
   * Достаёт ID сущности из значения поля (скаляр или массив).
   */
  private static function targetId(mixed $value): int {
    if (is_array($value)) {
      if (isset($value['target_id']) && is_numeric($value['target_id'])) {
        return (int) $value['target_id'];
      }
      if (isset($value[0]['target_id']) && is_numeric($value[0]['target_id'])) {
        return (int) $value[0]['target_id'];
      }
      return 0;
    }
    return is_numeric($value) ? (int) $value : 0;
  }

  /**
   * Достаёт ID загруженных файлов из значений формы.
   *
   * @return int[]
   *   ID файлов.
   */
  private static function extractFids(FormStateInterface $form_state): array {
    $fids = [];
    $add = static function ($values) use (&$fids): void {
      if (!is_array($values)) {
        $values = [$values];
      }
      foreach ($values as $fid) {
        if (is_numeric($fid) && (int) $fid > 0) {
          $fids[] = (int) $fid;
        }
      }
    };

    $value = $form_state->getValue('field_file');
    if (is_array($value)) {
      // Штатный виджет: [0 => ['fids' => [12], 'display' => 0, ...]].
      if (isset($value['fids'])) {
        $add($value['fids']);
      }
      foreach ($value as $item) {
        if (is_array($item) && isset($item['fids'])) {
          $add($item['fids']);
        }
      }
    }
    // Запасной вариант: значение поля - список fids или один fid.
    $direct = $form_state->getValue(['field_file', 0, 'fids']);
    if ($direct !== NULL && $direct !== '') {
      $add($direct);
    }
    return array_values(array_unique($fids));
  }

  /**
   * Сервис конкурсов.
   */
  private static function manager(): ContestManager {
    return \Drupal::service('astro_contest.manager');
  }

}
