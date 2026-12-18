<?php

declare(strict_types=1);

namespace Drupal\astro_poll\Controller;

use Drupal\astro_poll\PollManager;
use Drupal\Core\Controller\ControllerBase;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/**
 * Экспорт агрегированных результатов опроса: CSV и XLSX.
 *
 * Маршрут: GET /admin/content/polls/{node}/export/{format}. Право -
 * export astro_poll results. Отдаёт только опубликованный узел типа poll;
 * для остальных - 404, чтобы не раскрывать скрытые материалы.
 *
 * CSV: UTF-8 BOM, разделитель «;», заголовок «Вопрос;Вариант;Голоса;Процент».
 * XLSX: минимальная валидная книга SpreadsheetML (ZipArchive, без внешних
 * зависимостей): один лист «Результаты», шапка жирным, строки по вариантам.
 * Процент в обоих форматах - строка вида «12,5%».
 */
final class PollExportController extends ControllerBase {

  /**
   * Конструктор контроллера.
   */
  public function __construct(
    private readonly PollManager $pollManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('astro_poll.manager'));
  }

  /**
   * Отдаёт файл с результатами опроса.
   */
  public function download(NodeInterface $node, string $format): Response {
    if ($node->bundle() !== 'poll' || !$node->isPublished()) {
      throw new NotFoundHttpException((string) $this->t('Опрос не найден или ещё не опубликован.'));
    }

    $format = strtolower($format);
    if (!in_array($format, ['csv', 'xlsx'], TRUE)) {
      throw new NotFoundHttpException((string) $this->t('Такой формат выгрузки не поддерживается. Доступны CSV и XLSX.'));
    }

    try {
      $data = $this->pollManager->exportData($node);
      $nid = (int) $node->id();
      if ($format === 'csv') {
        return $this->csvResponse($nid, $data);
      }
      return $this->xlsxResponse($nid, $data);
    }
    catch (\Throwable $e) {
      $this->logger('astro_poll')->error('Опрос @nid: не удалось собрать экспорт @format: @message', [
        '@nid' => $node->id(),
        '@format' => $format,
        '@message' => $e->getMessage(),
      ]);
      throw new HttpException(500, (string) $this->t('Не удалось собрать файл. Попробуйте ещё раз чуть позже.'));
    }
  }

  /**
   * CSV-ответ с BOM, разделителем «;» и заголовком.
   *
   * @param int $nid
   *   ID опроса.
   * @param array{question: string, rows: array<int, array{option: string, votes: int, percent: string}>} $data
   *   Данные экспорта.
   */
  private function csvResponse(int $nid, array $data): Response {
    $handle = fopen('php://temp', 'r+');
    if ($handle === FALSE) {
      throw new \RuntimeException('Не удалось открыть временный поток для CSV.');
    }
    fwrite($handle, "\xEF\xBB\xBF");
    fputcsv($handle, [
      (string) $this->t('Вопрос'),
      (string) $this->t('Вариант'),
      (string) $this->t('Голоса'),
      (string) $this->t('Процент'),
    ], ';', '"', '');
    foreach ($data['rows'] as $row) {
      fputcsv($handle, [
        $data['question'],
        $row['option'],
        (string) $row['votes'],
        $row['percent'],
      ], ';', '"', '');
    }
    rewind($handle);
    $csv = stream_get_contents($handle);
    fclose($handle);
    if ($csv === FALSE) {
      throw new \RuntimeException('Не удалось прочитать CSV из временного потока.');
    }

    return new Response($csv, 200, [
      'Content-Type' => 'text/csv; charset=utf-8',
      'Content-Disposition' => 'attachment; filename="poll-' . $nid . '-results.csv"',
      'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
      'Pragma' => 'no-cache',
      'X-Content-Type-Options' => 'nosniff',
    ]);
  }

  /**
   * XLSX-ответ: минимальная книга SpreadsheetML через ZipArchive.
   *
   * @param int $nid
   *   ID опроса.
   * @param array{question: string, rows: array<int, array{option: string, votes: int, percent: string}>} $data
   *   Данные экспорта.
   */
  private function xlsxResponse(int $nid, array $data): Response {
    if (!class_exists(\ZipArchive::class)) {
      throw new ServiceUnavailableHttpException(NULL, (string) $this->t('На сервере недоступно расширение ZIP для формирования XLSX.'));
    }

    $sheetRows = [];
    $sheetRows[] = '<row r="1">'
      . $this->inlineStringCell('A1', (string) $this->t('Вопрос'), 1)
      . $this->inlineStringCell('B1', (string) $this->t('Вариант'), 1)
      . $this->inlineStringCell('C1', (string) $this->t('Голоса'), 1)
      . $this->inlineStringCell('D1', (string) $this->t('Процент'), 1)
      . '</row>';

    $rowNumber = 2;
    foreach ($data['rows'] as $row) {
      $sheetRows[] = '<row r="' . $rowNumber . '">'
        . $this->inlineStringCell('A' . $rowNumber, $data['question'])
        . $this->inlineStringCell('B' . $rowNumber, $row['option'])
        . $this->numberCell('C' . $rowNumber, (int) $row['votes'])
        . $this->inlineStringCell('D' . $rowNumber, $row['percent'])
        . '</row>';
      $rowNumber++;
    }

    $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
      . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
      . '<dimension ref="A1:D' . max(1, $rowNumber - 1) . '"/>'
      . '<sheetViews><sheetView workbookViewId="0"/></sheetViews>'
      . '<sheetFormatPr defaultRowHeight="15"/>'
      . '<cols>'
      . '<col min="1" max="1" width="48" customWidth="1"/>'
      . '<col min="2" max="2" width="36" customWidth="1"/>'
      . '<col min="3" max="3" width="10" customWidth="1"/>'
      . '<col min="4" max="4" width="12" customWidth="1"/>'
      . '</cols>'
      . '<sheetData>' . implode('', $sheetRows) . '</sheetData>'
      . '</worksheet>';

    $files = [
      '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
        . '</Types>',
      '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>',
      'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheets><sheet name="' . $this->xmlText((string) $this->t('Результаты')) . '" sheetId="1" r:id="rId1"/></sheets>'
        . '</workbook>',
      'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
        . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
        . '</Relationships>',
      'xl/styles.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<fonts count="2">'
        . '<font><sz val="11"/><name val="Calibri"/><family val="2"/></font>'
        . '<font><b/><sz val="11"/><name val="Calibri"/><family val="2"/></font>'
        . '</fonts>'
        . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
        . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="2">'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
        . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
        . '</cellXfs>'
        . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
        . '</styleSheet>',
      'xl/worksheets/sheet1.xml' => $sheet,
    ];

    $path = tempnam(sys_get_temp_dir(), 'astro_poll_');
    if ($path === FALSE) {
      throw new \RuntimeException('Не удалось создать временный файл для XLSX.');
    }
    $zip = new \ZipArchive();
    try {
      if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== TRUE) {
        throw new \RuntimeException('ZipArchive не смог открыть временный файл.');
      }
      foreach ($files as $name => $content) {
        if (!$zip->addFromString($name, $content)) {
          throw new \RuntimeException('ZipArchive не смог добавить файл ' . $name);
        }
      }
      if (!$zip->close()) {
        throw new \RuntimeException('ZipArchive не смог закрыть архив.');
      }
      $xlsx = file_get_contents($path);
      if ($xlsx === FALSE || $xlsx === '') {
        throw new \RuntimeException('Не удалось прочитать собранный XLSX.');
      }
    }
    finally {
      if (file_exists($path)) {
        @unlink($path);
      }
    }

    return new Response($xlsx, 200, [
      'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
      'Content-Disposition' => 'attachment; filename="poll-' . $nid . '-results.xlsx"',
      'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
      'Pragma' => 'no-cache',
      'X-Content-Type-Options' => 'nosniff',
    ]);
  }

  /**
   * Ячейка с inline-строкой (без sharedStrings).
   */
  private function inlineStringCell(string $ref, string $value, ?int $style = NULL): string {
    $styleAttr = $style !== NULL ? ' s="' . $style . '"' : '';
    return '<c r="' . $ref . '" t="inlineStr"' . $styleAttr . '><is><t xml:space="preserve">'
      . $this->xmlText($value) . '</t></is></c>';
  }

  /**
   * Числовая ячейка.
   */
  private function numberCell(string $ref, int|float $value): string {
    return '<c r="' . $ref . '"><v>' . $value . '</v></c>';
  }

  /**
   * Экранирует текст для XML и убирает недопустимые управляющие символы.
   */
  private function xmlText(string $value): string {
    $cleaned = preg_replace('/[^\x{0009}\x{000A}\x{000D}\x{0020}-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', $value);
    if (!is_string($cleaned)) {
      $cleaned = $value;
    }
    return htmlspecialchars($cleaned, ENT_XML1 | ENT_QUOTES, 'UTF-8');
  }

}
