<?php

declare(strict_types=1);

namespace Drupal\astro_community\Plugin\Filter;

use Drupal\astro_community\Service\MentionResolver;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\filter\Attribute\Filter;
use Drupal\filter\FilterProcessResult;
use Drupal\filter\Plugin\FilterBase;
use Drupal\filter\Plugin\FilterInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Превращает @упоминания в ссылки на профили читателей.
 *
 * Фильтр должен идти после ограничителя HTML и корректора разметки, чтобы
 * готовые ссылки не вырезались. Неизвестные имена остаются обычным текстом,
 * спецсимволы экранируются, атрибуты HTML и содержимое ссылок не меняются.
 */
#[Filter(
  id: 'astro_mentions',
  title: new TranslatableMarkup('Упоминания читателей (@имя)'),
  description: new TranslatableMarkup('Превращает @имя в ссылку на профиль читателя. Неизвестные имена остаются обычным текстом. Фильтр должен идти после ограничителя HTML и корректора разметки.'),
  type: FilterInterface::TYPE_TRANSFORM_IRREVERSIBLE,
  weight: 50,
)]
final class AstroMentions extends FilterBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    private readonly MentionResolver $mentionResolver,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('astro_community.mentions'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function process($text, $langcode) {
    $result = new FilterProcessResult($text);
    if (!is_string($text) || $text === '' || !str_contains($text, '@')) {
      return $result;
    }

    try {
      $replaced = $this->mentionResolver->replaceMentions($text);
      if ($replaced['html'] !== $text) {
        $result->setProcessedText($replaced['html']);
        $tags = ['user_list'];
        foreach ($replaced['uids'] as $uid) {
          $tags[] = 'user:' . $uid;
        }
        $result->addCacheTags($tags);
      }
    }
    catch (\Throwable $e) {
      // Упоминания не должны ломать вывод текста.
      return new FilterProcessResult($text);
    }

    return $result;
  }

  /**
   * {@inheritdoc}
   */
  public function tips($long = FALSE) {
    if ($long) {
      return $this->t('
        <p>Чтобы упомянуть читателя, напишите <code>@</code> и его имя, например <code>@nikki</code>.</p>
        <ul>
          <li>Имя превращается в ссылку на профиль читателя; ссылка открывается в той же вкладке.</li>
          <li>Неизвестные имена остаются обычным текстом, ошибка не показывается.</li>
          <li>Внутри существующих ссылок, <code>&lt;code&gt;</code> и <code>&lt;pre&gt;</code> упоминания не обрабатываются.</li>
          <li>Упомянутый читатель получает уведомление в центре уведомлений, если не отключил их в профиле.</li>
        </ul>');
    }

    return $this->t('Упомянуть читателя: <code>@имя</code>. Например: <code>@nikki</code>, согласен с тобой.');
  }

}
