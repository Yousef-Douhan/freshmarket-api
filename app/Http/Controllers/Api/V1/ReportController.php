<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Reports\ReportRequest;
use App\Services\Reports\BalancesReportService;
use App\Services\Reports\CashReportService;
use App\Services\Reports\DashboardService;
use App\Services\Reports\Export\ReportExporter;
use App\Services\Reports\InventoryReportService;
use App\Services\Reports\ProfitLossService;
use App\Services\Reports\PurchaseReportService;
use App\Services\Reports\ReportPeriod;
use App\Services\Reports\SalesReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * التقارير الاثنا عشر ولوحة التحكم. كل التقارير GET وتقبل ?from=&to= (تاريخ المحل المحلي، الافتراضي اليوم).
 * الاستجابة: { data: {...}, meta: { report, period, generated_at } }
 * ?format=pdf أو ?format=xlsx يعيد ملفاً للتنزيل بنفس البيانات والصلاحيات.
 *
 * reports.financial: sales-daily, sales-by-product, sales-by-category, profit-loss, purchases,
 *                    customer-debts, supplier-debts, cash-flow, expenses
 * reports.stock أو reports.financial: stock-value (القيمة لمن يملك reports.financial فقط), wastage, price-changes
 */
class ReportController extends Controller
{
    /** GET /api/v1/dashboard */
    public function dashboard(Request $request, DashboardService $service): JsonResponse
    {
        return response()->json(['data' => $service->build($request->user(), $request->attributes->get('device'))]);
    }

    /** GET /api/v1/reports/sales-daily?from=&to= */
    public function salesDaily(ReportRequest $request, SalesReportService $service): Response
    {
        $this->financial($request);
        $period = $request->period();

        return $this->respond($request, 'sales-daily', $period, $service->daily($request->user()->branch_id, $period));
    }

    /** GET /api/v1/reports/sales-by-product?from=&to=&sort=revenue|quantity|profit&direction=desc|asc&category_id=&limit= */
    public function salesByProduct(ReportRequest $request, SalesReportService $service): Response
    {
        $this->financial($request);
        $period = $request->period();

        return $this->respond($request, 'sales-by-product', $period, $service->byProduct(
            $request->user()->branch_id,
            $period,
            $request->validated('sort') ?? 'revenue',
            $request->validated('direction') ?? 'desc',
            $request->optionalInt('category_id'),
            $request->optionalInt('limit') ?? 100,
        ));
    }

    /** GET /api/v1/reports/sales-by-category?from=&to= */
    public function salesByCategory(ReportRequest $request, SalesReportService $service): Response
    {
        $this->financial($request);
        $period = $request->period();

        return $this->respond($request, 'sales-by-category', $period, $service->byCategory($request->user()->branch_id, $period));
    }

    /** GET /api/v1/reports/profit-loss?from=&to= */
    public function profitLoss(ReportRequest $request, ProfitLossService $service): Response
    {
        $this->financial($request);
        $period = $request->period();

        return $this->respond($request, 'profit-loss', $period, $service->compute($request->user()->branch_id, $period));
    }

    /** GET /api/v1/reports/purchases?from=&to=&supplier_id= */
    public function purchases(ReportRequest $request, PurchaseReportService $service): Response
    {
        $this->financial($request);
        $period = $request->period();

        return $this->respond($request, 'purchases', $period, $service->summary($request->user()->branch_id, $period, $request->optionalInt('supplier_id')));
    }

    /** GET /api/v1/reports/customer-debts?inactive_days=  (لحظي، لا يتأثر بالتاريخ) */
    public function customerDebts(ReportRequest $request, BalancesReportService $service): Response
    {
        $this->financial($request);

        return $this->respond($request, 'customer-debts', null, $service->customerDebts($request->user()->branch_id, $request->optionalInt('inactive_days')));
    }

    /** GET /api/v1/reports/supplier-debts  (لحظي) */
    public function supplierDebts(ReportRequest $request, BalancesReportService $service): Response
    {
        $this->financial($request);

        return $this->respond($request, 'supplier-debts', null, $service->supplierDebts($request->user()->branch_id));
    }

    /** GET /api/v1/reports/stock-value?category_id=  (لحظي) */
    public function stockValue(ReportRequest $request, InventoryReportService $service): Response
    {
        $this->stock($request);
        $data = $service->stockValue($request->user()->branch_id, $request->optionalInt('category_id'));

        if (! $request->user()->can('reports.financial')) {
            unset($data['totals']['stock_value']);
            $data['categories'] = array_map(function (array $c) {
                unset($c['stock_value']);

                return $c;
            }, $data['categories']);
        }

        return $this->respond($request, 'stock-value', null, $data);
    }

    /** GET /api/v1/reports/wastage?from=&to=&product_id= */
    public function wastage(ReportRequest $request, InventoryReportService $service): Response
    {
        $this->stock($request);
        $period = $request->period();

        return $this->respond($request, 'wastage', $period, $service->wastage($request->user()->branch_id, $period, $request->optionalInt('product_id')));
    }

    /** GET /api/v1/reports/price-changes?from=&to=&product_id=&price_type=sale|purchase */
    public function priceChanges(ReportRequest $request, InventoryReportService $service): Response
    {
        $this->stock($request);
        $period = $request->period();

        return $this->respond($request, 'price-changes', $period, $service->priceChanges(
            $request->user()->branch_id, $period, $request->optionalInt('product_id'), $request->validated('price_type') ?? 'sale',
        ));
    }

    /** GET /api/v1/reports/cash-flow?from=&to=&cash_account_id= */
    public function cashFlow(ReportRequest $request, CashReportService $service): Response
    {
        $this->financial($request);
        $period = $request->period();

        return $this->respond($request, 'cash-flow', $period, $service->cashFlow($request->user()->branch_id, $period, $request->optionalInt('cash_account_id')));
    }

    /** GET /api/v1/reports/expenses?from=&to=&category_id= */
    public function expenses(ReportRequest $request, CashReportService $service): Response
    {
        $this->financial($request);
        $period = $request->period();

        return $this->respond($request, 'expenses', $period, $service->expenses($request->user()->branch_id, $period, $request->optionalInt('category_id')));
    }

    private function financial(Request $request): void
    {
        abort_unless($request->user()->can('reports.financial'), 403);
    }

    private function stock(Request $request): void
    {
        abort_unless($request->user()->canAny(['reports.stock', 'reports.financial']), 403);
    }

    /** @param array<string, mixed> $data */
    private function respond(ReportRequest $request, string $report, ?ReportPeriod $period, array $data): Response
    {
        $format = $request->validated('format') ?? 'json';
        if (in_array($format, ReportExporter::FORMATS, true)) {
            return app(ReportExporter::class)->export($format, $report, $data, $request->user()->branch, $period);
        }

        return response()->json([
            'data' => $data,
            'meta' => [
                'report' => $report,
                'period' => $period?->toArray(),
                'generated_at' => now()->toIso8601ZuluString('millisecond'),
            ],
        ]);
    }
}
