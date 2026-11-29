<?php

namespace App\Services\Reports\Export;

use App\Models\Branch;
use App\Services\Reports\ReportPeriod;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * تصدير أي تقرير إلى PDF (mPDF، من اليمين لليسار بخط يدعم العربية) أو Excel (PhpSpreadsheet، ورقة لكل قسم).
 * الأرقام تُكتب في Excel كأرقام حقيقية بتنسيق مناسب حتى يمكن جمعها وفرزها هناك.
 */
class ReportExporter
{
    public const FORMATS = ['pdf', 'xlsx'];

    private const NUMBER_FORMATS = [
        'money' => NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1, // #,##0.00
        'qty' => '#,##0.000',
        'int' => '0',
    ];

    /** @param array<string, mixed> $data */
    public function export(string $format, string $report, array $data, Branch $branch, ?ReportPeriod $period): Response
    {
        $tables = new ReportTables($branch->timezone);
        $sections = $tables->sections($report, $data);
        $title = ReportTables::TITLES[$report];
        $subtitle = $this->subtitle($branch, $period);
        $fileName = $report.($period ? "_{$period->from->toDateString()}_{$period->to->toDateString()}" : '_'.now($branch->timezone)->toDateString());

        return $format === 'pdf'
            ? $this->pdf($tables, $sections, $title, $subtitle, $branch, $fileName.'.pdf')
            : $this->xlsx($tables, $sections, $title, $subtitle, $fileName.'.xlsx');
    }

    private function subtitle(Branch $branch, ?ReportPeriod $period): string
    {
        $now = CarbonImmutable::now($branch->timezone)->format('Y-m-d H:i');

        return $period === null
            ? "الأرصدة كما في {$now}"
            : ($period->from->equalTo($period->to)
                ? "يوم {$period->from->toDateString()}"
                : "من {$period->from->toDateString()} إلى {$period->to->toDateString()}");
    }

    private function pdf(ReportTables $tables, array $sections, string $title, string $subtitle, Branch $branch, string $fileName): Response
    {
        $tempDir = storage_path('app/mpdf');
        File::ensureDirectoryExists($tempDir);

        $wide = collect($sections)->max(fn (array $s) => count($s['columns'])) > 7;

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => $wide ? 'A4-L' : 'A4',
            'tempDir' => $tempDir,
            'default_font' => 'dejavusans',
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
            'margin_top' => 12,
            'margin_bottom' => 14,
            'margin_left' => 10,
            'margin_right' => 10,
        ]);
        $mpdf->SetDirectionality('rtl');
        $mpdf->SetTitle($title);
        $mpdf->SetHTMLFooter('<div style="font-size:8pt;color:#666;text-align:center">'.e($branch->name_ar).' - صفحة {PAGENO} من {nbpg}</div>');
        $mpdf->WriteHTML($this->html($tables, $sections, $title, $subtitle, $branch));
        $content = $mpdf->Output($fileName, Destination::STRING_RETURN);

        // mPDF يحتفظ بمراجع دائرية (خطوط، جداول OTL): نحررها فوراً بدل انتظار جامع القمامة
        unset($mpdf);
        gc_collect_cycles();

        return response($content, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$fileName.'"',
        ]);
    }

    private function html(ReportTables $tables, array $sections, string $title, string $subtitle, Branch $branch): string
    {
        $css = 'body{font-family:dejavusans;font-size:9pt;color:#222}
            h1{font-size:15pt;margin:0 0 2px}
            .sub{color:#555;font-size:9pt;margin-bottom:10px}
            h2{font-size:11pt;margin:14px 0 4px;color:#1b5e20}
            table{width:100%;border-collapse:collapse}
            th{background:#e8f5e9;border:0.5px solid #9e9e9e;padding:4px;font-size:8.5pt}
            td{border:0.5px solid #bdbdbd;padding:3px 4px}
            td.n{text-align:left;direction:ltr}
            tr.total td{font-weight:bold;background:#f5f5f5}
            .empty{color:#777;padding:6px}';

        $out = '<html dir="rtl"><head><style>'.$css.'</style></head><body>';
        $out .= '<h1>'.e($title).'</h1><div class="sub">'.e($branch->name_ar).' &nbsp;|&nbsp; '.e($subtitle).'</div>';

        foreach ($sections as $section) {
            $out .= count($sections) > 1 ? '<h2>'.e($section['title']).'</h2>' : '';

            if ($section['rows'] === []) {
                $out .= '<div class="empty">لا توجد بيانات في هذه الفترة.</div>';

                continue;
            }

            $out .= '<table><thead><tr>';
            foreach ($section['columns'] as [, $label]) {
                $out .= '<th>'.e($label).'</th>';
            }
            $out .= '</tr></thead><tbody>';

            $rows = $section['rows'];
            foreach ($rows as $row) {
                $out .= '<tr>'.$this->htmlCells($tables, $section['columns'], $row).'</tr>';
            }
            if ($section['totals'] !== null) {
                $out .= '<tr class="total">'.$this->htmlCells($tables, $section['columns'], $section['totals']).'</tr>';
            }
            $out .= '</tbody></table>';
        }

        return $out.'</body></html>';
    }

    private function htmlCells(ReportTables $tables, array $columns, array $row): string
    {
        $cells = '';
        foreach ($columns as [$key, , $type]) {
            $numeric = in_array($type, ['money', 'qty', 'int', 'percent'], true);
            $cells .= '<td'.($numeric ? ' class="n"' : '').'>'.e($tables->display($row[$key] ?? null, $type)).'</td>';
        }

        return $cells;
    }

    private function xlsx(ReportTables $tables, array $sections, string $title, string $subtitle, string $fileName): BinaryFileResponse
    {
        $book = new Spreadsheet;
        $book->getProperties()->setTitle($title)->setCreator('FreshMarket');
        $book->removeSheetByIndex(0);
        $usedNames = [];

        foreach ($sections as $section) {
            $sheet = $book->createSheet();
            $sheet->setTitle($this->sheetName($section['title'], $usedNames));
            $sheet->setRightToLeft(true);
            $this->fillSheet($sheet, $tables, $section, $title, $subtitle);
        }

        $book->setActiveSheetIndex(0);

        $path = tempnam(sys_get_temp_dir(), 'fm_xlsx_');
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();
        unset($book);
        gc_collect_cycles();

        return response()->download($path, $fileName, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend();
    }

    private function fillSheet(Worksheet $sheet, ReportTables $tables, array $section, string $title, string $subtitle): void
    {
        $columns = $section['columns'];
        $last = count($columns);

        $sheet->setCellValue([1, 1], $title.' - '.$section['title']);
        $sheet->getStyle([1, 1])->getFont()->setBold(true)->setSize(14);
        $sheet->setCellValue([1, 2], $subtitle);

        $headerRow = 4;
        foreach ($columns as $i => [, $label]) {
            $sheet->setCellValue([$i + 1, $headerRow], $label);
        }
        $header = $sheet->getStyle([1, $headerRow, $last, $headerRow]);
        $header->getFont()->setBold(true);
        $header->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E8F5E9');

        $r = $headerRow + 1;
        foreach ($section['rows'] as $row) {
            $this->writeRow($sheet, $tables, $columns, $row, $r++);
        }
        if ($section['totals'] !== null && $section['rows'] !== []) {
            $this->writeRow($sheet, $tables, $columns, $section['totals'], $r);
            $sheet->getStyle([1, $r, $last, $r])->getFont()->setBold(true);
        }

        if ($section['rows'] !== []) {
            $sheet->setAutoFilter([1, $headerRow, $last, $headerRow + count($section['rows'])]);
        }
        $sheet->freezePane([1, $headerRow + 1]);

        for ($c = 1; $c <= $last; $c++) {
            $sheet->getColumnDimensionByColumn($c)->setAutoSize(true);
        }
    }

    private function writeRow(Worksheet $sheet, ReportTables $tables, array $columns, array $row, int $r): void
    {
        foreach ($columns as $i => [$key, , $type]) {
            $value = $row[$key] ?? null;
            $cell = [$i + 1, $r];

            if ($value === null || $value === '') {
                continue;
            }

            if (isset(self::NUMBER_FORMATS[$type]) && is_numeric($value)) {
                $sheet->setCellValueExplicit($cell, (string) $value, DataType::TYPE_NUMERIC);
                $sheet->getStyle($cell)->getNumberFormat()->setFormatCode(self::NUMBER_FORMATS[$type]);
            } elseif ($type === 'percent' && is_numeric($value)) {
                // نخزن النسبة ككسر (0.4 = 40%) ليفهمها Excel كنسبة
                $sheet->setCellValueExplicit($cell, (string) BigDecimal::of((string) $value)->dividedBy(100, 6), DataType::TYPE_NUMERIC);
                $sheet->getStyle($cell)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_PERCENTAGE_00);
            } else {
                $sheet->setCellValueExplicit($cell, $tables->display($value, $type), DataType::TYPE_STRING);
            }
        }
    }

    /** اسم ورقة Excel: 31 حرفاً كحد أقصى، بلا \ / ? * [ ] :، وغير مكرر. */
    private function sheetName(string $title, array &$used): string
    {
        $name = mb_substr(str_replace(['\\', '/', '?', '*', '[', ']', ':'], ' ', $title), 0, 28);
        $candidate = $name;
        for ($i = 2; in_array($candidate, $used, true); $i++) {
            $candidate = $name.' '.$i;
        }
        $used[] = $candidate;

        return $candidate;
    }
}
