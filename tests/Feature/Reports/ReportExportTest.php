<?php

namespace Tests\Feature\Reports;

use App\Enums\WastageReason;
use App\Models\Device;
use App\Models\ExpenseCategory;
use App\Models\Product;
use App\Models\User;
use App\Services\Expenses\ExpenseService;
use App\Services\Inventory\WastageService;
use App\Services\Reports\Export\ReportTables;
use App\Services\Sales\SaleInput;
use App\Services\Sales\SaleItemInput;
use App\Services\Sales\SalePaymentInput;
use App\Services\Sales\SaleService;
use Database\Seeders\RolesAndPermissionsSeeder as Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AuthenticatesApi;
use Tests\Concerns\BuildsCatalog;
use Tests\TestCase;

class ReportExportTest extends TestCase
{
    use AuthenticatesApi, BuildsCatalog, RefreshDatabase;

    private User $manager;

    private Device $device;

    private Product $tomato;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBasics();
        $this->travelTo('2026-11-29 10:00:00');

        $this->manager = $this->admin();
        $this->device = $this->deviceFor($this->manager);
        $this->tomato = $this->product('طماطم', '5.00', '3.00');
        $this->stockIn($this->tomato, '100', '3.00');

        // بيع 10 كغم = 50 (تكلفة 30)، تالف 1 كغم = 3، مصروف 7 ← صافي الربح 10
        app(SaleService::class)->create($this->manager, $this->device, new SaleInput(
            items: [new SaleItemInput($this->unitOf($this->tomato)->id, '10')],
            payments: [new SalePaymentInput($this->cashMethod()->id, '50')],
        ));
        app(WastageService::class)->record($this->manager, $this->device, $this->tomato, '1', WastageReason::Overripe);
        app(ExpenseService::class)->create($this->manager, $this->device, ExpenseCategory::where('name_ar', 'الكهرباء')->sole(), '7', $this->cashMethod());

        $this->actingAsDevice($this->manager);
    }

    /** @return iterable<string, array{string}> */
    public static function reports(): iterable
    {
        foreach (array_keys(ReportTables::TITLES) as $report) {
            yield $report => [$report];
        }
    }

    #[Test]
    #[DataProvider('reports')]
    public function the_report_exports_to_pdf_and_excel(string $report): void
    {
        $pdf = $this->getJson("/api/v1/reports/{$report}?from=2026-11-29&to=2026-11-29&format=pdf")->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->assertStringContainsString("{$report}_", $pdf->headers->get('Content-Disposition'));
        unset($pdf);

        $book = $this->workbook($this->getJson("/api/v1/reports/{$report}?from=2026-11-29&to=2026-11-29&format=xlsx")->assertOk());
        $this->assertGreaterThanOrEqual(1, $book->getSheetCount());
        $this->assertTrue($book->getSheet(0)->getRightToLeft());
        $book->disconnectWorksheets();
    }

    #[Test]
    public function the_excel_profit_and_loss_has_the_lines_and_real_numbers(): void
    {
        $book = $this->workbook($this->getJson('/api/v1/reports/profit-loss?from=2026-11-29&to=2026-11-29&format=xlsx')->assertOk());
        $sheet = $book->getSheet(0);

        $this->assertStringContainsString('الأرباح والخسائر', (string) $sheet->getCell('A1')->getValue());
        $this->assertSame('يوم 2026-11-29', $sheet->getCell('A2')->getValue());
        $this->assertSame('البند', $sheet->getCell('A4')->getValue());

        $lines = [];
        for ($r = 5; $r <= $sheet->getHighestRow(); $r++) {
            $lines[$sheet->getCell([1, $r])->getValue()] = $sheet->getCell([2, $r])->getValue();
        }
        $this->assertSame('50.00', $lines['صافي المبيعات']);
        $this->assertSame('-30.00', $lines['تكلفة البضاعة المباعة']);
        $this->assertSame('-3.00', $lines['التالف والهدر']);
        $this->assertSame('-7.00', $lines['المصروفات التشغيلية']);
        $this->assertSame('10.00', $lines['صافي الربح']);

        // ورقة المصروفات: المبلغ رقم حقيقي وليس نصاً
        $expenses = $book->getSheet(1);
        $this->assertSame('الكهرباء', $expenses->getCell('A5')->getValue());
        $this->assertEquals(7, $expenses->getCell('C5')->getValue());
        $this->assertSame('n', $expenses->getCell('C5')->getDataType());
        $this->assertSame('الإجمالي', $expenses->getCell('A6')->getValue());
    }

    #[Test]
    public function the_excel_sales_by_product_writes_numbers_quantities_and_percentages(): void
    {
        $sheet = $this->workbook($this->getJson('/api/v1/reports/sales-by-product?from=2026-11-29&to=2026-11-29&format=xlsx')->assertOk())->getSheet(0);

        $headers = [];
        for ($c = 1; $c <= 10; $c++) {
            $headers[$sheet->getCell([$c, 4])->getValue()] = $c;
        }

        $this->assertSame('طماطم', $sheet->getCell([$headers['المنتج'], 5])->getValue());
        $this->assertEquals(10, $sheet->getCell([$headers['الكمية الصافية'], 5])->getValue());
        $this->assertSame('#,##0.000', $sheet->getStyle([$headers['الكمية الصافية'], 5])->getNumberFormat()->getFormatCode());
        $this->assertEquals(50, $sheet->getCell([$headers['الإيراد'], 5])->getValue());
        $this->assertEquals(0.4, $sheet->getCell([$headers['هامش الربح %'], 5])->getValue());
        $this->assertSame('الإجمالي', $sheet->getCell([$headers['المنتج'], 6])->getValue());
        $this->assertEquals(20, $sheet->getCell([$headers['الربح'], 6])->getValue());
    }

    #[Test]
    public function export_keeps_the_same_permissions_and_hides_cost_from_the_inventory_manager(): void
    {
        $this->actingAsRole(Roles::CASHIER);
        $this->get('/api/v1/reports/profit-loss?format=pdf', ['Accept' => 'application/json'])->assertForbidden();

        $this->actingAsRole(Roles::INVENTORY_MANAGER);
        $this->get('/api/v1/reports/profit-loss?format=xlsx', ['Accept' => 'application/json'])->assertForbidden();

        $sheet = $this->workbook($this->getJson('/api/v1/reports/stock-value?format=xlsx')->assertOk())->getSheet(0);
        $headers = [];
        for ($c = 1; $c <= 10; $c++) {
            $headers[] = $sheet->getCell([$c, 4])->getValue();
        }
        $this->assertContains('المنتجات', $headers);
        $this->assertNotContains('القيمة بالتكلفة', $headers);
    }

    #[Test]
    public function an_unknown_format_is_rejected(): void
    {
        $this->getJson('/api/v1/reports/profit-loss?format=docx')->assertStatus(422)->assertJsonValidationErrors('format');
    }

    private function workbook(TestResponse $response): Spreadsheet
    {
        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $response->headers->get('Content-Type'));
        $path = $response->baseResponse->getFile()->getPathname();
        $this->assertSame('PK', file_get_contents($path, length: 2));

        $book = IOFactory::load($path);
        @unlink($path);

        return $book;
    }
}
