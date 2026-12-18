<?php

declare(strict_types=1);

namespace Drupal\astro_quiz\Controller;

use Drupal\astro_points\PointsManager;
use Drupal\astro_quiz\PersonalityQuiz;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\node\NodeInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Приём ответов личностного теста, подсчёт и сохранение результата.
 *
 * Маршрут POST /quiz/{node}/submit:
 * - тело запроса: {"answers": [0, 2, 1, ...]} — индексы выбранных вариантов
 *   по порядку вопросов;
 * - архетип считается на сервере по весам вопросов, клиент веса не получает;
 * - авторизованному пользователю результат сохраняется в astro_quiz_attempt,
 *   баллы начисляются через astro_points.manager (действие quiz);
 * - анонимный пользователь получает результат без сохранения и баллов.
 */
final class QuizPersonalityController extends ControllerBase {

  /**
   * Имя таблицы попыток.
   */
  private const ATTEMPT_TABLE = 'astro_quiz_attempt';

  /**
   * Конструктор контроллера.
   */
  public function __construct(
    private readonly PersonalityQuiz $personalityQuiz,
    private readonly Connection $database,
    private readonly TimeInterface $time,
    private readonly LoggerInterface $logger,
    private readonly ?PointsManager $pointsManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $pointsManager = $container->has('astro_points.manager')
      ? $container->get('astro_points.manager')
      : NULL;

    return new static(
      $container->get('astro_quiz.personality'),
      $container->get('database'),
      $container->get('datetime.time'),
      $container->get('logger.channel.astro_quiz'),
      $pointsManager instanceof PointsManager ? $pointsManager : NULL,
    );
  }

  /**
   * Проверяет ответы, считает результат и сохраняет попытку.
   */
  public function submit(Request $request, NodeInterface $node): JsonResponse {
    if ($node->bundle() !== 'quiz') {
      return $this->error('Материал не является квизом.', 404);
    }
    if (($node->get('field_quiz_type')->value ?? '') !== 'personality') {
      return $this->error('Для этого квиза прохождение пока не подключено.', 400);
    }

    $payload = $this->decodeRequest($request);
    if ($payload === NULL) {
      return $this->error('Некорректный запрос.', 400);
    }
    $answers = $payload['answers'] ?? NULL;
    if (!is_array($answers)) {
      return $this->error('Не переданы ответы на вопросы.', 400);
    }

    try {
      $score = $this->personalityQuiz->score($node, $answers);
    }
    catch (\InvalidArgumentException $e) {
      return $this->error($e->getMessage(), 422);
    }

    try {
      $result = $this->personalityQuiz->buildResultPayload($node, $score['archetype'], $score['scores']);
    }
    catch (\Throwable $e) {
      $this->logger->error('Не удалось собрать результат квиза @nid: @message', [
        '@nid' => $node->id(),
        '@message' => $e->getMessage(),
      ]);
      return $this->error('Не удалось определить результат. Попробуйте позже.', 500);
    }

    $uid = (int) $this->currentUser()->id();
    $saved = FALSE;
    $points = 0;
    $attemptId = NULL;

    if ($uid > 0) {
      $attemptId = $this->saveAttempt($node, $uid, $score);
      $saved = $attemptId !== NULL;

      if ($saved && $this->pointsManager !== NULL) {
        $points = $this->awardPoints($node, $uid, $attemptId);
      }
    }

    return new JsonResponse([
      'result' => $result,
      'saved' => $saved,
      'points_awarded' => $points,
      'logged_in' => $uid > 0,
      'attempt_id' => $attemptId,
    ], 200, ['Cache-Control' => 'no-store, private']);
  }

  /**
   * Разбирает тело запроса: JSON или обычная POST-форма.
   *
   * @return array<string, mixed>|null
   *   Данные запроса или NULL, если тело не разобрать.
   */
  private function decodeRequest(Request $request): ?array {
    $content = (string) $request->getContent();
    if (trim($content) !== '') {
      try {
        $data = json_decode($content, TRUE, 512, JSON_THROW_ON_ERROR);
      }
      catch (\JsonException) {
        return NULL;
      }
      return is_array($data) ? $data : NULL;
    }

    $data = $request->request->all();
    return $data !== [] ? $data : NULL;
  }

  /**
   * Сохраняет попытку прохождения.
   *
   * @param \Drupal\node\NodeInterface $node
   *   Квиз.
   * @param int $uid
   *   Пользователь.
   * @param array{archetype: string, scores: array<string, int>, answers: array<int, int>} $score
   *   Рассчитанный результат.
   *
   * @return int|null
   *   ID попытки или NULL, если записать не удалось.
   */
  private function saveAttempt(NodeInterface $node, int $uid, array $score): ?int {
    try {
      return (int) $this->database->insert(self::ATTEMPT_TABLE)
        ->fields([
          'nid' => (int) $node->id(),
          'uid' => $uid,
          'archetype' => $score['archetype'],
          'scores' => json_encode($score['scores'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
          'answers' => json_encode($score['answers'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
          'points' => 0,
          'transaction_id' => NULL,
          'created' => (int) $this->time->getRequestTime(),
        ])
        ->execute();
    }
    catch (\Throwable $e) {
      $this->logger->error('Не удалось сохранить попытку квиза @nid: @message', [
        '@nid' => $node->id(),
        '@message' => $e->getMessage(),
      ]);
      return NULL;
    }
  }

  /**
   * Начисляет баллы за прохождение и привязывает транзакцию к попытке.
   *
   * @param \Drupal\node\NodeInterface $node
   *   Квиз.
   * @param int $uid
   *   Пользователь.
   * @param int $attemptId
   *   ID попытки.
   *
   * @return int
   *   Начисленные баллы или 0, если начисление не выполнено (лимит, отключено).
   */
  private function awardPoints(NodeInterface $node, int $uid, int $attemptId): int {
    try {
      $transaction = $this->pointsManager?->award($uid, 'quiz', NULL, 'node', $node->id());
      if ($transaction === NULL) {
        return 0;
      }

      $points = (int) $transaction->getPoints();
      $this->database->update(self::ATTEMPT_TABLE)
        ->fields([
          'points' => $points,
          'transaction_id' => (int) $transaction->id(),
        ])
        ->condition('id', $attemptId)
        ->execute();

      return $points;
    }
    catch (\Throwable $e) {
      // Результат уже сохранён: ошибка начисления не должна ломать прохождение.
      $this->logger->error('Не удалось начислить баллы за квиз @nid пользователю @uid: @message', [
        '@nid' => $node->id(),
        '@uid' => $uid,
        '@message' => $e->getMessage(),
      ]);
      return 0;
    }
  }

  /**
   * Формирует JSON-ответ с ошибкой.
   */
  private function error(string $message, int $status): JsonResponse {
    return new JsonResponse(['error' => $message], $status, ['Cache-Control' => 'no-store, private']);
  }

}
