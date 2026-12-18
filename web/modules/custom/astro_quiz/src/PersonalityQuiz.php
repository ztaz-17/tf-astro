<?php

declare(strict_types=1);

namespace Drupal\astro_quiz;

use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Render\RendererInterface;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\ParagraphInterface;

/**
 * Подсчёт результата личностного теста и сборка ответа для виджета.
 *
 * Соглашения для личностного теста (field_quiz_type = personality):
 * - Каждый вариант ответа работает на один из архетипов A, B, C, D.
 * - field_question_weight (integer, multiple): вес 1 = A, 2 = B, 3 = C,
 *   4 = D. Дельта веса соответствует дельте варианта в
 *   field_question_option. Если веса пусты (или для варианта вес не задан),
 *   вариант определяется по порядку: 1-й = A, 2-й = B, 3-й = C, 4-й = D.
 * - field_result_min_score у quiz_result хранит код архетипа: 1 = A, 2 = B,
 *   3 = C, 4 = D. Если код не задан, результат берётся по порядку:
 *   результат 0 = A, 1 = B, 2 = C, 3 = D.
 * - Победитель — архетип с максимальной суммой; при равенстве выигрывает
 *   тот, что раньше в порядке A, B, C, D.
 */
final class PersonalityQuiz {

  /**
   * Порядок архетипов, он же порядок приоритета при ничьей.
   */
  public const ARCHETYPES = ['A', 'B', 'C', 'D'];

  /**
   * Человекочитаемые названия архетипов (запасной вариант для заголовка).
   */
  public const ARCHETYPE_NAMES = [
    'A' => 'Исследователь',
    'B' => 'Изобретатель',
    'C' => 'Капитан',
    'D' => 'Первопроходец',
  ];

  /**
   * Вес варианта → архетип.
   */
  public const WEIGHT_TO_ARCHETYPE = [
    1 => 'A',
    2 => 'B',
    3 => 'C',
    4 => 'D',
  ];

  /**
   * Конструктор сервиса.
   */
  public function __construct(
    private readonly RendererInterface $renderer,
    private readonly FileUrlGeneratorInterface $fileUrlGenerator,
  ) {}

  /**
   * Возвращает вопросы теста в порядке поля field_quiz_questions.
   *
   * @return \Drupal\paragraphs\ParagraphInterface[]
   *   Параграфы quiz_question.
   */
  public function getQuestions(NodeInterface $node): array {
    $questions = [];
    if (!$node->hasField('field_quiz_questions')) {
      return $questions;
    }
    foreach ($node->get('field_quiz_questions') as $item) {
      $paragraph = $item->entity;
      if ($paragraph instanceof ParagraphInterface && $paragraph->bundle() === 'quiz_question') {
        $questions[] = $paragraph;
      }
    }
    return $questions;
  }

  /**
   * Считает суммы по архетипам и выбирает победителя.
   *
   * @param \Drupal\node\NodeInterface $node
   *   Квиз.
   * @param array<int|string, int|string> $answers
   *   Ответы: ключ — индекс вопроса (с 0), значение — индекс варианта (с 0).
   *
   * @return array{archetype: string, scores: array<string, int>, answers: array<int, int>}
   *   Победитель, суммы по A/B/C/D и нормализованные ответы.
   *
   * @throws \InvalidArgumentException
   *   Если вопросы не настроены, ответов не хватает или вариант некорректен.
   */
  public function score(NodeInterface $node, array $answers): array {
    $questions = $this->getQuestions($node);
    if ($questions === []) {
      throw new \InvalidArgumentException('В тесте пока нет вопросов.');
    }
    if (count($answers) !== count($questions)) {
      throw new \InvalidArgumentException('Ответьте на все вопросы теста.');
    }

    $scores = array_fill_keys(self::ARCHETYPES, 0);
    $normalized = [];

    foreach ($questions as $index => $question) {
      if (!array_key_exists($index, $answers)) {
        throw new \InvalidArgumentException('Ответьте на все вопросы теста.');
      }
      $rawOption = $answers[$index];
      if (!is_int($rawOption) && !(is_string($rawOption) && $rawOption !== '' && ctype_digit($rawOption))) {
        throw new \InvalidArgumentException('Некорректный вариант ответа.');
      }
      $optionIndex = (int) $rawOption;

      $options = $question->get('field_question_option')->getValue();
      if ($optionIndex < 0 || !array_key_exists($optionIndex, $options)) {
        throw new \InvalidArgumentException('Выбран несуществующий вариант ответа.');
      }

      $archetype = $this->resolveOptionArchetype($question, $optionIndex);
      if ($archetype === NULL) {
        throw new \InvalidArgumentException('Вопрос настроен некорректно: вариант не привязан к архетипу.');
      }

      $scores[$archetype]++;
      $normalized[$index] = $optionIndex;
    }

    // Ничья решается приоритетом A > B > C > D: строгое «больше» оставляет
    // победителем более ранний архетип.
    $winner = self::ARCHETYPES[0];
    foreach (self::ARCHETYPES as $archetype) {
      if ($scores[$archetype] > $scores[$winner]) {
        $winner = $archetype;
      }
    }

    return [
      'archetype' => $winner,
      'scores' => $scores,
      'answers' => $normalized,
    ];
  }

  /**
   * Возвращает архетип, на который работает вариант вопроса.
   *
   * @param \Drupal\paragraphs\ParagraphInterface $question
   *   Вопрос quiz_question.
   * @param int $optionIndex
   *   Индекс варианта в field_question_option (с 0).
   *
   * @return string|null
   *   Архетип A/B/C/D или NULL, если вариант не существует.
   */
  public function resolveOptionArchetype(ParagraphInterface $question, int $optionIndex): ?string {
    $options = $question->get('field_question_option')->getValue();
    if ($optionIndex < 0 || !array_key_exists($optionIndex, $options)) {
      return NULL;
    }

    $weights = $question->get('field_question_weight')->getValue();
    $weight = NULL;
    if ($weights !== [] && array_key_exists($optionIndex, $weights)) {
      $weight = $weights[$optionIndex]['value'] ?? NULL;
    }

    // Веса не заданы (или для варианта пусты) — порядок вариантов.
    if ($weight !== NULL && $weight !== '') {
      $archetype = self::WEIGHT_TO_ARCHETYPE[(int) $weight] ?? NULL;
      if ($archetype !== NULL) {
        return $archetype;
      }
    }

    return self::ARCHETYPES[$optionIndex] ?? NULL;
  }

  /**
   * Находит результат теста для архетипа.
   *
   * @param \Drupal\node\NodeInterface $node
   *   Квиз.
   * @param string $archetype
   *   Архетип A/B/C/D.
   *
   * @return \Drupal\paragraphs\ParagraphInterface|null
   *   Параграф quiz_result или NULL.
   */
  public function getResultForArchetype(NodeInterface $node, string $archetype): ?ParagraphInterface {
    $results = [];
    if ($node->hasField('field_quiz_results')) {
      foreach ($node->get('field_quiz_results') as $item) {
        $paragraph = $item->entity;
        if ($paragraph instanceof ParagraphInterface && $paragraph->bundle() === 'quiz_result') {
          $results[] = $paragraph;
        }
      }
    }
    if ($results === []) {
      return NULL;
    }

    $code = array_search($archetype, self::ARCHETYPES, TRUE);
    if ($code === FALSE) {
      return NULL;
    }
    $resultCode = $code + 1;

    // Основной контракт: field_result_min_score хранит код архетипа 1..4.
    foreach ($results as $result) {
      $value = $result->get('field_result_min_score')->value ?? NULL;
      if ($value !== NULL && $value !== '' && (int) $value === $resultCode) {
        return $result;
      }
    }

    // Запасной вариант: результаты перечислены в порядке A, B, C, D.
    return $results[$code] ?? NULL;
  }

  /**
   * Собирает данные результата для отдачи в JSON виджету.
   *
   * @param \Drupal\node\NodeInterface $node
   *   Квиз.
   * @param string $archetype
   *   Победивший архетип.
   * @param array<string, int> $scores
   *   Суммы по архетипам.
   *
   * @return array<string, mixed>
   *   Заголовок, отрендеренное описание, изображение и суммы.
   *
   * @throws \RuntimeException
   *   Если для архетипа не настроен результат.
   */
  public function buildResultPayload(NodeInterface $node, string $archetype, array $scores): array {
    $result = $this->getResultForArchetype($node, $archetype);
    if ($result === NULL) {
      throw new \RuntimeException(sprintf('Для архетипа %s не настроен результат теста.', $archetype));
    }

    $title = trim((string) ($result->get('field_result_title')->value ?? ''));
    if ($title === '') {
      $title = self::ARCHETYPE_NAMES[$archetype] ?? $archetype;
    }

    $description = '';
    if ($result->hasField('field_result_description') && !$result->get('field_result_description')->isEmpty()) {
      $build = $result->get('field_result_description')->view([
        'label' => 'hidden',
        'type' => 'text_default',
      ]);
      $description = trim((string) $this->renderer->renderInIsolation($build));
    }

    $image = NULL;
    if ($result->hasField('field_result_image') && !$result->get('field_result_image')->isEmpty()) {
      $file = $result->get('field_result_image')->entity;
      if ($file !== NULL) {
        $imageValues = $result->get('field_result_image')->getValue();
        $image = [
          'url' => $this->fileUrlGenerator->generateString($file->getFileUri()),
          'alt' => (string) ($imageValues[0]['alt'] ?? ''),
        ];
      }
    }

    return [
      'archetype' => $archetype,
      'archetype_name' => self::ARCHETYPE_NAMES[$archetype] ?? $title,
      'title' => $title,
      'description' => $description,
      'image' => $image,
      'scores' => $scores,
      'result_id' => (int) $result->id(),
    ];
  }

}
