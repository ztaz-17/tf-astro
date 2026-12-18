<?php

declare(strict_types=1);

namespace Drupal\astro_poll\Form;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\astro_poll\PollManager;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Общие настройки голосования: /admin/config/astro/polls.
 *
 * Право - administer site configuration. Даты, варианты, тип ответа и
 * видимость результатов задаются в каждом опросе отдельно; здесь только
 * правила, действующие на все опросы.
 */
final class PollSettingsForm extends ConfigFormBase {

  /**
   * Конструктор формы.
   */
  public function __construct(
    ConfigFactoryInterface $config_factory,
    TypedConfigManagerInterface $typed_config_manager,
  ) {
    parent::__construct($config_factory, $typed_config_manager);
  }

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
    return [PollManager::SETTINGS_NAME];
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'astro_poll_settings_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config(PollManager::SETTINGS_NAME);
    $settings = $config->get() ?: [];

    $defaults = [
      'allow_change' => FALSE,
      'anonymous_voting' => TRUE,
      'anonymous_captcha' => TRUE,
      'anonymous_by_ip' => TRUE,
    ];
    foreach ($defaults as $key => $default) {
      $defaults[$key] = array_key_exists($key, $settings) ? (bool) $settings[$key] : $default;
    }

    $form['intro'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('Общие настройки голосования. Даты, варианты, тип ответа и видимость результатов задаются в каждом опросе отдельно.'),
    ];

    $form['allow_change'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Разрешить менять голос'),
      '#description' => $this->t('Если включено, читатель может проголосовать заново, и новый выбор заменит предыдущий. Если выключено, повторный голос блокируется.'),
      '#default_value' => $defaults['allow_change'],
    ];

    $form['anonymous_voting'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Разрешить голосовать без регистрации'),
      '#description' => $this->t('Гости голосуют по cookie браузера; если cookie недоступна, используется запасная проверка по IP. Зарегистрированные читатели голосуют по аккаунту.'),
      '#default_value' => $defaults['anonymous_voting'],
    ];

    $form['anonymous_captcha'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Спрашивать пример у гостей'),
      '#description' => $this->t('Перед голосованием гость решает простой арифметический пример. Защищает от накрутки. Авторизованным пример не показывается. Настройка работает только при включённом голосовании без регистрации.'),
      '#default_value' => $defaults['anonymous_captcha'],
      '#states' => [
        'visible' => [
          ':input[name="anonymous_voting"]' => ['checked' => TRUE],
        ],
      ],
    ];

    $form['anonymous_by_ip'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Учитывать IP, если cookie недоступна'),
      '#description' => $this->t('Если браузер не сохранил cookie, повторный голос с того же адреса блокируется. IP хранится только в виде хеша.'),
      '#default_value' => $defaults['anonymous_by_ip'],
      '#states' => [
        'visible' => [
          ':input[name="anonymous_voting"]' => ['checked' => TRUE],
        ],
      ],
    ];

    $form['hints'] = [
      '#type' => 'html_tag',
      '#tag' => 'div',
      '#value' => $this->t('<p>Настройки действуют на все опросы сразу. Уже отданные голоса не пересчитываются.</p><p>Право на экспорт результатов даёт разрешение <code>export astro_poll results</code>.</p>'),
      '#attributes' => ['class' => ['ast-poll__note']],
    ];

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $this->config(PollManager::SETTINGS_NAME)
      ->set('allow_change', (bool) $form_state->getValue('allow_change'))
      ->set('anonymous_voting', (bool) $form_state->getValue('anonymous_voting'))
      ->set('anonymous_captcha', (bool) $form_state->getValue('anonymous_captcha'))
      ->set('anonymous_by_ip', (bool) $form_state->getValue('anonymous_by_ip'))
      ->save();

    // Своё сообщение на русском вместо английской строки ядра.
    $this->messenger()->addStatus($this->t('Настройки опросов сохранены.'));
  }

}
