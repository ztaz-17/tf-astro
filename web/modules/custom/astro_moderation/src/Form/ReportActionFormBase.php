<?php

declare(strict_types=1);

namespace Drupal\astro_moderation\Form;

use Drupal\astro_moderation\Entity\CommentReportInterface;
use Drupal\astro_moderation\ModerationManagerInterface;
use Drupal\comment\CommentInterface;
use Drupal\Component\Render\MarkupInterface;
use Drupal\Component\Utility\Html;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Url;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Общая база форм действий модератора по жалобе.
 */
abstract class ReportActionFormBase extends FormBase {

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
   * Загружает жалобу из параметра маршрута.
   */
  protected function getReport(): CommentReportInterface {
    $parameter = $this->getRouteMatch()->getParameter('comment_report');
    if ($parameter instanceof CommentReportInterface) {
      return $parameter;
    }
    if ($parameter !== NULL) {
      $report = $this->entityTypeManager->getStorage('comment_report')->load($parameter);
      if ($report instanceof CommentReportInterface) {
        return $report;
      }
    }

    throw new NotFoundHttpException();
  }

  /**
   * Подключает стили и классы админ-формы.
   */
  protected function prepareForm(array &$form): void {
    $form['#attributes']['class'][] = 'astro-moderation-form';
    $form['#attached']['library'][] = 'astro_moderation/moderation';
  }

  /**
   * Кнопка «Отмена»: возвращает в очередь жалоб.
   */
  protected function cancelAction(): array {
    return [
      '#type' => 'link',
      '#title' => $this->t('Отмена'),
      '#url' => Url::fromRoute('astro_moderation.reports', [], ['query' => ['status' => 'all']]),
      '#attributes' => ['class' => ['button']],
    ];
  }

  /**
   * Сводка по жалобе и комментарию для формы решения.
   */
  protected function reportSummary(CommentReportInterface $report): string {
    $reporter = $report->get('uid')->entity;
    $reporterName = $reporter instanceof UserInterface
      ? trim((string) $reporter->getDisplayName())
      : (string) $this->t('Пользователь #@id', ['@id' => $report->getReporterId()]);
    if ($reporterName === '') {
      $reporterName = (string) $this->t('Пользователь #@id', ['@id' => $report->getReporterId()]);
    }

    $html = '<p>' . $this->t('Жалоба #@rid от @reporter. Причина: @reason.', [
      '@rid' => $report->id(),
      '@reporter' => $reporterName,
      '@reason' => $this->moderationManager->getReasonLabel($report->getReason()),
    ]) . '</p>';

    $details = $report->getDetails();
    if ($details !== '') {
      $html .= '<p class="astro-moderation__quote-label">' . $this->t('Пояснение заявителя') . '</p>';
      $html .= '<blockquote class="astro-moderation__excerpt">' . nl2br(Html::escape($details)) . '</blockquote>';
    }

    $comment = $report->getComment();
    if ($comment instanceof CommentInterface) {
      $data = $this->moderationManager->getCommentData($comment, 300);
      $meta = $this->t('Комментарий @author', ['@author' => $data['author_name']]);
      if ($data['node_title'] !== '') {
        $meta .= ' · ' . Html::escape($data['node_title']);
      }
      $html .= '<p class="astro-moderation__quote-label">' . $meta . '</p>';
      if ($data['excerpt'] !== '') {
        $html .= '<blockquote class="astro-moderation__excerpt">' . Html::escape($data['excerpt']) . '</blockquote>';
      }
    }
    else {
      $html .= '<p class="astro-moderation__notice">' . $this->t('Комментарий не найден: возможно, он уже удалён.') . '</p>';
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
