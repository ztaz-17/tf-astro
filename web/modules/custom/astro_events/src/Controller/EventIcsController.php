<?php

declare(strict_types=1);

namespace Drupal\astro_events\Controller;

use Drupal\astro_events\IcsFormatter;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Выгрузка события в календарь: GET /event/{node}/ics.
 *
 * Отдаёт ICS только для опубликованного события с заполненным field_datetime.
 * Неопубликованное событие, другой тип материала или отсутствие даты дают 404,
 * чтобы не раскрывать существование скрытых материалов и не отдавать пустой
 * календарь. Ответ не кэшируется ни страничным кэшем, ни браузером.
 */
final class EventIcsController extends ControllerBase {

  /**
   * Конструктор контроллера.
   */
  public function __construct(
    private readonly IcsFormatter $icsFormatter,
    private readonly TimeInterface $time,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('astro_events.ics_formatter'),
      $container->get('datetime.time'),
    );
  }

  /**
   * Отдаёт файл event-{nid}.ics для опубликованного события.
   */
  public function download(NodeInterface $node): Response {
    if ($node->bundle() !== 'event' || !$node->isPublished()) {
      throw new NotFoundHttpException();
    }

    $start = $this->eventStart($node);
    if ($start === NULL) {
      throw new NotFoundHttpException();
    }

    $nid = (int) $node->id();
    $url = $node->toUrl('canonical', ['absolute' => TRUE])->toString();
    $description = '';
    if ($node->hasField('field_description') && !$node->get('field_description')->isEmpty()) {
      $description = (string) ($node->get('field_description')->value ?? '');
    }
    $location = '';
    if ($node->hasField('field_place') && !$node->get('field_place')->isEmpty()) {
      $location = (string) ($node->get('field_place')->value ?? '');
    }

    $ics = $this->icsFormatter->build(
      (string) $node->label(),
      $description,
      $location,
      $start,
      $url,
      IcsFormatter::uid($nid, $url),
      (int) $this->time->getRequestTime(),
    );

    return new Response($ics, 200, [
      'Content-Type' => 'text/calendar; charset=utf-8',
      'Content-Disposition' => 'attachment; filename="event-' . $nid . '.ics"',
      'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
      'Pragma' => 'no-cache',
      'X-Content-Type-Options' => 'nosniff',
    ]);
  }

  /**
   * Достаёт дату начала события из field_datetime.
   *
   * Поле datetime хранит значение в UTC; пустое или битое значение означает,
   * что события с датой нет и ICS отдавать нечего.
   */
  private function eventStart(NodeInterface $node): ?\DateTimeImmutable {
    if (!$node->hasField('field_datetime') || $node->get('field_datetime')->isEmpty()) {
      return NULL;
    }

    $raw = (string) ($node->get('field_datetime')->value ?? '');
    return IcsFormatter::parseStoredDate($raw);
  }

}
