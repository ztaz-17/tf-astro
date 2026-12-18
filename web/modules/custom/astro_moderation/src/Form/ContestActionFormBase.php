<?php

declare(strict_types=1);

namespace Drupal\astro_moderation\Form;

use Drupal\astro_moderation\Entity\ContestReportInterface;
use Drupal\astro_moderation\ModerationManagerInterface;
use Drupal\Component\Render\MarkupInterface;
use Drupal\Component\Utility\Html;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Общая база форм действий модератора по жалобе на работу конкурса.
 */
abstract class ContestActionFormBase extends FormBase {

  /**
   * Конструктор базы.
   */
  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly ModerationManagerInterface $moderationManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('astro_moderation.manager'),
    );
  }

  /**
   * Загружает жалобу на работу из параметра маршрута.
   */
  protected function getReport(): ContestReportInterface {
    $parameter = $this->getRouteMatch()->getParameter('contest_report');
    if ($parameter instanceof ContestReportInterface) {
      return $parameter;
    }
    if ($parameter !== NULL) {
      $report = $this->entityTypeManager->getStorage('contest_report')->load($parameter);
      if ($report instanceof ContestReportInterface) {
        return $report;
      }
    }

    throw new NotFoundHttpException();
  }

  /**
   * Подключает стили и классы формы.
   */
  protected function prepareForm(array &$form): void {
    $form['#attributes']['class'][] = 'astro-moderation-form';
    $form['#attached']['library'][] = 'astro_moderation/moderation';
  }

  /**
   * Кнопка «Отмена»: возвращает в очередь жалоб на работы.
   */
  protected function cancelAction(): array {
    return [
      '#type' => 'link',
      '#title' => $this->t('Отмена'),
      '#url' => Url::fromRoute('astro_moderation.contest_reports', [], ['query' => ['status' => 'all']]),
      '#attributes' => ['class' => ['button']],
    ];
  }

  /**
   * Сводка по жалобе и работе для формы решения.
   */
  protected function reportSummary(ContestReportInterface $report): string {
    $reporter = $report->get('uid')->entity;
    if ($reporter instanceof UserInterface) {
      $reporterName = trim((string) $reporter->getDisplayName());
    }
    elseif ($report->getReporterId() > 0) {
      $reporterName = (string) $this->t('Пользователь удалён');
    }
    else {
      $reporterName = (string) $this->t('Пользователь #@id', ['@id' => $report->getReporterId()]);
    }

    $html = '<p>' . $this->t('Жалоба #@rid от @reporter. Причина: @reason.', [
      '@rid' => $report->id(),
      '@reporter' => $reporterName,
      '@reason' => $this->moderationManager->getReasonLabel($report->getReason()),
    ]) . '</p>';

    $note = $report->getNote();
    if ($note !== '') {
      $html .= '<p class="astro-moderation__quote-label">' . $this->t('Пояснение заявителя') . '</p>';
      $html .= '<blockquote class="astro-moderation__excerpt">' . nl2br(Html::escape($note)) . '</blockquote>';
    }

    $entry = $report->getEntry();
    if ($entry instanceof NodeInterface && $entry->bundle() === 'contest_entry') {
      $data = $this->moderationManager->getContestEntryData($entry, 300);
      $meta = $this->t('Работа «@title»', ['@title' => $data['title']]);
      $meta .= ' · ' . $this->t('автор: @author', ['@author' => $data['author_name']]);
      if ($data['contest_title'] !== '') {
        $meta .= ' · ' . Html::escape($data['contest_title']);
      }
      $meta .= ' · ' . Html::escape($data['status_label']);
      $html .= '<p class="astro-moderation__quote-label">' . $meta . '</p>';
      if ($data['excerpt'] !== '') {
        $html .= '<blockquote class="astro-moderation__excerpt">' . Html::escape($data['excerpt']) . '</blockquote>';
      }
    }
    else {
      $html .= '<p class="astro-moderation__notice">' . $this->t('Работа не найдена: возможно, она уже удалена.') . '</p>';
    }

    return $html;
  }

  /**
   * Текст-предупреждение или пояснение в форме.
   */
  protected function notice(string|MarkupInterface $text): array {
    return [
      '#markup' => '<p class="astro-moderation__notice">' . $text . '</p>',
    ];
  }

}
