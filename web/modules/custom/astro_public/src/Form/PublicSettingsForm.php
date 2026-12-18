<?php

declare(strict_types=1);

namespace Drupal\astro_public\Form;

use Drupal\Component\Utility\UrlHelper;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Настройки витрины, UTM-меток, комплекта и раздела «Читать».
 */
final class PublicSettingsForm extends ConfigFormBase {

  /**
   * Статусы комплекта: машинный ключ => подпись.
   */
  private const PACKAGE_STATUSES = [
    '' => 'Не указан',
    'predzakaz' => 'Предзаказ',
    'v_prodazhe' => 'В продаже',
    'net_dannyh' => 'Нет данных',
  ];

  /**
   * Поля UTM-меток.
   */
  private const UTM_FIELDS = [
    'utm_source' => 'utm_source',
    'utm_medium' => 'utm_medium',
    'utm_campaign' => 'utm_campaign',
    'utm_content' => 'utm_content (для общих и запасных ссылок)',
  ];

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('config.factory'),
      $container->get('config.typed'),
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['astro_public.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'astro_public_settings_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('astro_public.settings');
    $package = $config->get('package');
    $package = is_array($package) ? $package : [];
    $quotes = $config->get('read_quotes');
    $quotes = is_array($quotes) ? array_values($quotes) : [];

    $form['#prefix'] = '<div class="astro-public-settings">';
    $form['#suffix'] = '</div>';

    $form['intro'] = [
      '#markup' => '<p>' . $this->t('Витрина ведёт в существующий магазин: сайт не принимает оплату и не хранит заказы. Цены, статусы и SKU книг редактируются в самих книгах, комплект и UTM-метки - здесь.') . '</p>',
    ];

    $form['shop'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Магазин и UTM-метки'),
      '#tree' => TRUE,
    ];

    $form['shop']['shop_base_url'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Базовый URL магазина'),
      '#default_value' => (string) $config->get('shop_base_url'),
      '#maxlength' => 255,
      '#description' => $this->t('Например, https://www.book2024.tf.ru/. Используется как запасная ссылка, если у карточки или комплекта не задана своя ссылка. Пустое значение - ссылки на магазин не выводятся.'),
    ];

    foreach (self::UTM_FIELDS as $key => $label) {
      $form['shop'][$key] = [
        '#type' => 'textfield',
        '#title' => $label,
        '#default_value' => (string) $config->get($key),
        '#maxlength' => 128,
        '#description' => $key === 'utm_content'
          ? $this->t('Латиница, цифры, дефис, подчёркивание. Для карточек книг и комплекта подставляются book1, book2 и package; эта настройка - для общих и запасных ссылок на магазин. Пустое значение - параметр не добавляется.')
          : $this->t('Латиница, цифры, дефис, подчёркивание. Пустое значение - параметр не добавляется.'),
      ];
    }

    $form['shop']['offer_url'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Ссылка на оферту'),
      '#default_value' => (string) $config->get('offer_url'),
      '#maxlength' => 255,
      '#description' => $this->t('Внутренний путь (/offer) или внешний URL. Пустое значение - ссылка не выводится.'),
    ];

    $form['shop']['privacy_url'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Ссылка на политику конфиденциальности'),
      '#default_value' => (string) $config->get('privacy_url'),
      '#maxlength' => 255,
      '#description' => $this->t('Внутренний путь (/privacy) или внешний URL. Пустое значение - ссылка не выводится.'),
    ];

    $form['package'] = [
      '#type' => 'details',
      '#title' => $this->t('Комплект'),
      '#open' => TRUE,
      '#tree' => TRUE,
    ];

    $form['package']['enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Показывать комплект в магазине'),
      '#default_value' => (bool) ($package['enabled'] ?? TRUE),
    ];

    $form['package']['title'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Название комплекта'),
      '#default_value' => (string) ($package['title'] ?? ''),
      '#maxlength' => 255,
    ];

    $form['package']['description'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Описание комплекта'),
      '#default_value' => (string) ($package['description'] ?? ''),
      '#rows' => 3,
    ];

    $form['package']['price'] = [
      '#type' => 'number',
      '#title' => $this->t('Цена комплекта, ₽'),
      '#default_value' => isset($package['price']) && $package['price'] !== NULL && $package['price'] !== '' ? (string) $package['price'] : '',
      '#min' => 0,
      '#step' => '0.01',
      '#description' => $this->t('Оставьте пустым, если цена ещё не подтверждена: на странице будет написано «Цена уточняется».'),
    ];

    $form['package']['sku'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Артикул комплекта (SKU)'),
      '#default_value' => (string) ($package['sku'] ?? ''),
      '#maxlength' => 128,
    ];

    $form['package']['status'] = [
      '#type' => 'select',
      '#title' => $this->t('Статус комплекта'),
      '#options' => self::PACKAGE_STATUSES,
      '#default_value' => (string) ($package['status'] ?? ''),
      '#description' => $this->t('«Предзаказ» показывает кнопку оформления предзаказа, «В продаже» - кнопку покупки комплекта.'),
    ];

    $form['package']['url'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Ссылка на комплект в магазине'),
      '#default_value' => (string) ($package['url'] ?? ''),
      '#maxlength' => 255,
      '#description' => $this->t('Внешний URL карточки комплекта или внутренний путь. Пустое значение - используется базовый URL магазина (с UTM-меткой package).'),
    ];

    $form['read'] = [
      '#type' => 'details',
      '#title' => $this->t('Раздел «Читать»'),
      '#open' => TRUE,
      '#tree' => TRUE,
    ];

    $form['read']['read_intro'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Вступление'),
      '#default_value' => (string) $config->get('read_intro'),
      '#rows' => 4,
      '#description' => $this->t('Текст под заголовком страницы «Читать».'),
    ];

    $form['read']['read_cta_label'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Подпись кнопки перехода в магазин'),
      '#default_value' => (string) $config->get('read_cta_label'),
      '#maxlength' => 128,
    ];

    $quoteCount = max(count($quotes) + 2, 6);

    $form['read']['read_quotes'] = [
      '#type' => 'table',
      '#tree' => TRUE,
      '#header' => [
        $this->t('Текст цитаты'),
        $this->t('Источник'),
      ],
      '#empty' => $this->t('Цитаты не добавлены.'),
    ];
    $form['read']['read_quotes_help'] = [
      '#markup' => '<p>' . $this->t('Цитаты из статей, аннотаций и других материалов проекта, а не из книг. У каждой должен быть источник. Пустые строки не сохраняются; последние две строки оставлены для добавления новых цитат.') . '</p>',
    ];

    $rows = $quotes;
    while (count($rows) < $quoteCount) {
      $rows[] = ['text' => '', 'source' => ''];
    }
    foreach (array_values($rows) as $index => $quote) {
      $quote = is_array($quote) ? $quote : [];
      $form['read']['read_quotes'][$index] = [
        'text' => [
          '#type' => 'textarea',
          '#title' => $this->t('Текст цитаты @number', ['@number' => $index + 1]),
          '#title_display' => 'invisible',
          '#default_value' => (string) ($quote['text'] ?? ''),
          '#rows' => 2,
        ],
        'source' => [
          '#type' => 'textfield',
          '#title' => $this->t('Источник цитаты @number', ['@number' => $index + 1]),
          '#title_display' => 'invisible',
          '#default_value' => (string) ($quote['source'] ?? ''),
          '#maxlength' => 255,
        ],
      ];
    }

    // Ссылки на страницы для быстрой проверки после сохранения.
    $preview = [];
    foreach (['astro_public.read' => 'Читать', 'astro_public.shop' => 'Магазин'] as $route => $label) {
      try {
        $preview[] = '<a href="' . Url::fromRoute($route)->toString() . '" target="_blank" rel="noopener">' . $label . '</a>';
      }
      catch (\Throwable) {
        // Маршрут недоступен - просто не показываем ссылку.
      }
    }
    if ($preview !== []) {
      $form['preview'] = [
        '#markup' => '<p>' . $this->t('Открыть страницы:') . ' ' . implode(', ', $preview) . '</p>',
        '#weight' => 100,
      ];
    }

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);

    $shop = $form_state->getValue('shop');
    $shop = is_array($shop) ? $shop : [];

    $linkFields = [
      'shop_base_url' => 'Базовый URL магазина',
      'offer_url' => 'Ссылка на оферту',
      'privacy_url' => 'Ссылка на политику конфиденциальности',
    ];
    foreach ($linkFields as $key => $label) {
      $value = trim((string) ($shop[$key] ?? ''));
      if ($value !== '' && !$this->isValidLinkValue($value)) {
        $form_state->setErrorByName('shop][' . $key, $this->t('@label: укажите внешний адрес (https://...) или внутренний путь с ведущим слешем (/offer).', ['@label' => $label]));
      }
    }

    foreach (array_keys(self::UTM_FIELDS) as $key) {
      $value = trim((string) ($shop[$key] ?? ''));
      if ($value !== '' && !preg_match('/^[A-Za-z0-9_.~-]+$/', $value)) {
        $form_state->setErrorByName('shop][' . $key, $this->t('UTM-метка может содержать только латиницу, цифры, дефис, подчёркивание, точку и тильду.'));
      }
    }

    $package = $form_state->getValue('package');
    if (is_array($package)) {
      $price = trim((string) ($package['price'] ?? ''));
      if ($price !== '' && (!is_numeric($price) || (float) $price < 0)) {
        $form_state->setErrorByName('package][price', $this->t('Цена комплекта должна быть числом 0 или больше.'));
      }
      $url = trim((string) ($package['url'] ?? ''));
      if ($url !== '' && !$this->isValidLinkValue($url)) {
        $form_state->setErrorByName('package][url', $this->t('Ссылка на комплект: укажите внешний адрес (https://...) или внутренний путь с ведущим слешем.'));
      }
    }

    $read = $form_state->getValue('read');
    $read = is_array($read) ? $read : [];
    $quotes = $read['read_quotes'] ?? [];
    if (is_array($quotes)) {
      foreach ($quotes as $index => $row) {
        if (!is_array($row)) {
          continue;
        }
        $text = trim((string) ($row['text'] ?? ''));
        $source = trim((string) ($row['source'] ?? ''));
        if ($text === '' && $source === '') {
          continue;
        }
        if ($text === '') {
          $form_state->setErrorByName("read][read_quotes][$index][text", $this->t('Укажите текст цитаты.'));
        }
        if ($source === '') {
          $form_state->setErrorByName("read][read_quotes][$index][source", $this->t('Укажите источник цитаты.'));
        }
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $config = $this->config('astro_public.settings');

    $shop = $form_state->getValue('shop');
    $shop = is_array($shop) ? $shop : [];
    $config->set('shop_base_url', trim((string) ($shop['shop_base_url'] ?? '')));
    foreach (array_keys(self::UTM_FIELDS) as $key) {
      $config->set($key, trim((string) ($shop[$key] ?? '')));
    }
    $config->set('offer_url', trim((string) ($shop['offer_url'] ?? '')));
    $config->set('privacy_url', trim((string) ($shop['privacy_url'] ?? '')));

    $packageIn = $form_state->getValue('package');
    $packageIn = is_array($packageIn) ? $packageIn : [];
    $price = trim((string) ($packageIn['price'] ?? ''));
    $config->set('package', [
      'enabled' => (bool) ($packageIn['enabled'] ?? FALSE),
      'title' => trim((string) ($packageIn['title'] ?? '')),
      'description' => trim((string) ($packageIn['description'] ?? '')),
      'price' => $price === '' ? NULL : (float) $price,
      'sku' => trim((string) ($packageIn['sku'] ?? '')),
      'status' => (string) ($packageIn['status'] ?? ''),
      'url' => trim((string) ($packageIn['url'] ?? '')),
    ]);

    $read = $form_state->getValue('read');
    $read = is_array($read) ? $read : [];
    $quotesIn = $read['read_quotes'] ?? [];
    $quotes = [];
    if (is_array($quotesIn)) {
      foreach ($quotesIn as $row) {
        if (!is_array($row)) {
          continue;
        }
        $text = trim((string) ($row['text'] ?? ''));
        $source = trim((string) ($row['source'] ?? ''));
        if ($text === '' || $source === '') {
          continue;
        }
        $quotes[] = [
          'text' => $text,
          'source' => $source,
        ];
      }
    }
    $config->set('read_quotes', $quotes);
    $config->set('read_intro', trim((string) ($read['read_intro'] ?? '')));
    $config->set('read_cta_label', trim((string) ($read['read_cta_label'] ?? '')));

    $config->save();
    $this->messenger()->addStatus($this->t('Настройки публичных страниц сохранены.'));
  }

  /**
   * Проверяет, что значение - внешний http(s)-URL или внутренний путь.
   */
  private function isValidLinkValue(string $value): bool {
    if (str_starts_with($value, '/') && !str_starts_with($value, '//')) {
      return UrlHelper::isValid($value, FALSE);
    }
    return (bool) preg_match('#^https?://#i', $value) && UrlHelper::isValid($value, TRUE);
  }

}
