<?php

declare(strict_types=1);

namespace Drupal\astro_moderation;

use Drupal\astro_moderation\Entity\CommentReportInterface;
use Drupal\astro_moderation\Entity\ContestReportInterface;
use Drupal\astro_moderation\Entity\ForumReportInterface;
use Drupal\comment\CommentInterface;
use Drupal\node\NodeInterface;

/**
 * Управляет жалобами на комментарии, решениями модераторов и журналом.
 */
interface ModerationManagerInterface {

  /**
   * Максимальная длина причины скрытия, пояснения к жалобе и заметки.
   */
  public const MAX_TEXT_LENGTH = 1000;

  /**
   * Возвращает список причин жалобы: код => подпись.
   *
   * @return array<string, string>
   *   Причины жалобы.
   */
  public function getReasonOptions(): array;

  /**
   * Возвращает подпись причины по машинному коду.
   */
  public function getReasonLabel(string $reason): string;

  /**
   * Возвращает описания причин: код => пояснение.
   *
   * @return array<string, string>
   *   Описания причин.
   */
  public function getReasonDescriptions(): array;

  /**
   * Нужно ли обязательное пояснение для причины (например, «Другое»).
   */
  public function isNoteRequired(string $reason): bool;

  /**
   * Возвращает подпись статуса жалобы.
   */
  public function getReportStatusLabel(string $status): string;

  /**
   * Возвращает подпись действия журнала.
   */
  public function getActionLabel(string $action): string;

  /**
   * Создаёт жалобу на комментарий.
   *
   * @throws \InvalidArgumentException
   *   Если причина неизвестна или текст слишком длинный.
   * @throws \RuntimeException
   *   Если комментарий скрыт или жалоба уже отправлена и рассматривается.
   */
  public function createReport(CommentInterface $comment, int $uid, string $reason, string $details = ''): CommentReportInterface;

  /**
   * Проверяет, есть ли у пользователя новая (нерассмотренная) жалоба.
   */
  public function hasPendingReport(int $commentId, int $uid): bool;

  /**
   * Мягко удалён ли комментарий средствами astro_community.
   *
   * Если модуль сообщества не установлен или таблицы удалённых комментариев
   * нет, возвращает FALSE.
   */
  public function isCommentDeleted(int $commentId): bool;

  /**
   * Скрывает комментарий по жалобе и закрывает все новые жалобы на него.
   *
   * @throws \InvalidArgumentException
   *   Если причина пуста или слишком длинная.
   * @throws \RuntimeException
   *   Если комментарий не найден.
   */
  public function hideComment(CommentReportInterface $report, string $reason): void;

  /**
   * Восстанавливает скрытый комментарий по жалобе.
   *
   * @throws \InvalidArgumentException
   *   Если причина слишком длинная.
   * @throws \RuntimeException
   *   Если комментарий не найден.
   */
  public function restoreComment(CommentReportInterface $report, string $reason = ''): void;

  /**
   * Отклоняет новую жалобу, не меняя комментарий.
   *
   * @throws \InvalidArgumentException
   *   Если заметка слишком длинная.
   * @throws \RuntimeException
   *   Если жалоба уже рассмотрена.
   */
  public function rejectReport(CommentReportInterface $report, string $note = ''): void;

  /**
   * Создаёт жалобу на тему форума.
   *
   * @throws \InvalidArgumentException
   *   Если причина неизвестна, текст слишком длинный или для «Другое» нет пояснения.
   * @throws \RuntimeException
   *   Если тема не forum_topic, скрыта, своя или жалоба уже рассматривается.
   */
  public function createForumReport(NodeInterface $topic, int $uid, string $reason, string $note = ''): ForumReportInterface;

  /**
   * Есть ли у пользователя новая жалоба на тему.
   */
  public function hasPendingForumReport(int $topicId, int $uid): bool;

  /**
   * Скрывает тему по жалобе (unpublish) и закрывает новые жалобы на неё.
   *
   * @throws \InvalidArgumentException
   *   Если причина пуста или слишком длинная.
   * @throws \RuntimeException
   *   Если тема не найдена.
   */
  public function hideForumTopic(ForumReportInterface $report, string $reason): void;

  /**
   * Восстанавливает тему по жалобе (publish).
   *
   * @throws \InvalidArgumentException
   *   Если причина слишком длинная.
   * @throws \RuntimeException
   *   Если тема не найдена.
   */
  public function restoreForumTopic(ForumReportInterface $report, string $reason = ''): void;

  /**
   * Отклоняет новую жалобу на тему, не меняя тему.
   *
   * @throws \InvalidArgumentException
   *   Если заметка слишком длинная.
   * @throws \RuntimeException
   *   Если жалоба уже рассмотрена.
   */
  public function rejectForumReport(ForumReportInterface $report, string $note = ''): void;

  /**
   * Можно ли заблокировать пользователя (не админ, не сам модератор, активен).
   */
  public function canBlockUser(int $uid): bool;

  /**
   * Блокирует пользователя (user.status = 0) и пишет запись user_blocked.
   *
   * @throws \InvalidArgumentException
   *   Если причина пуста или слишком длинная.
   * @throws \RuntimeException
   *   Если пользователь не найден, это администратор/сам модератор или уже заблокирован.
   */
  public function blockUser(int $uid, string $reason): void;

  /**
   * Собирает данные темы форума для очереди и форм.
   *
   * @return array{
   *   id: int,
   *   title: string,
   *   url: \Drupal\Core\Url|null,
   *   author_name: string,
   *   author_id: int,
   *   author_url: \Drupal\Core\Url|null,
   *   excerpt: string,
   *   category: string,
   *   created: int,
   *   published: bool,
   *   exists: bool
   * }
   *   Нормализованные данные темы.
   */
  public function getForumTopicData(NodeInterface $topic, int $length = 220): array;

  /**
   * Создаёт жалобу на работу конкурса.
   *
   * @throws \InvalidArgumentException
   *   Если причина неизвестна, текст слишком длинный или для «Другое» нет пояснения.
   * @throws \RuntimeException
   *   Если узел не contest_entry, работа своя, скрыта, дисквалифицирована или жалоба уже рассматривается.
   */
  public function createContestReport(NodeInterface $entry, int $uid, string $reason, string $note = ''): ContestReportInterface;

  /**
   * Есть ли у пользователя новая жалоба на работу.
   */
  public function hasPendingContestReport(int $entryId, int $uid): bool;

  /**
   * Скрывает работу по жалобе: field_entry_status = rejected.
   *
   * @throws \InvalidArgumentException
   *   Если причина пуста или слишком длинная.
   * @throws \RuntimeException
   *   Если работа не найдена.
   */
  public function hideContestEntry(ContestReportInterface $report, string $reason): void;

  /**
   * Восстанавливает работу по жалобе: field_entry_status = published.
   *
   * @throws \InvalidArgumentException
   *   Если причина слишком длинная.
   * @throws \RuntimeException
   *   Если работа не найдена.
   */
  public function restoreContestEntry(ContestReportInterface $report, string $reason = ''): void;

  /**
   * Дисквалифицирует работу по жалобе: field_entry_status = disqualified.
   *
   * @throws \InvalidArgumentException
   *   Если причина пуста или слишком длинная.
   * @throws \RuntimeException
   *   Если работа не найдена.
   */
  public function disqualifyContestEntry(ContestReportInterface $report, string $reason): void;

  /**
   * Отклоняет новую жалобу на работу, не меняя работу.
   *
   * @throws \InvalidArgumentException
   *   Если заметка слишком длинная.
   * @throws \RuntimeException
   *   Если жалоба уже рассмотрена.
   */
  public function rejectContestReport(ContestReportInterface $report, string $note = ''): void;

  /**
   * Собирает данные работы конкурса для очереди и форм.
   *
   * @return array{
   *   id: int,
   *   title: string,
   *   url: \Drupal\Core\Url|null,
   *   author_id: int,
   *   author_name: string,
   *   author_url: \Drupal\Core\Url|null,
   *   excerpt: string,
   *   contest_title: string,
   *   nomination: string,
   *   age_category: string,
   *   status: string,
   *   status_label: string,
   *   public: bool,
   *   created: int,
   *   exists: bool
   * }
   *   Нормализованные данные работы.
   */
  public function getContestEntryData(NodeInterface $entry, int $length = 220): array;

  /**
   * Собирает данные комментария для очереди, журнала и форм.
   *
   * @return array{
   *   id: int,
   *   author_id: int,
   *   author_name: string,
   *   author_url: \Drupal\Core\Url|null,
   *   excerpt: string,
   *   node_title: string,
   *   url: \Drupal\Core\Url|null,
   *   created: int,
   *   published: bool,
   *   exists: bool
   * }
   *   Нормализованные данные комментария.
   */
  public function getCommentData(CommentInterface $comment, int $length = 220): array;

}
