<?php

namespace Tests\Feature\Reports;

use App\Enums\PriceType;
use App\Enums\WastageReason;
use App\Models\Device;
use App\Models\ExpenseCategory;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Services\Expenses\ExpenseService;
use App\Services\Inventory\WastageService;
use App\Services\Payments\PaymentService;
use App\Services\Pricing\PriceChangeItem;
use App\Services\Pricing\PriceService;
use App\Services\Sales\SaleInput;
use App\Services\Sales\SaleItemInput;
use App\Services\Sales\SalePaymentInput;
use App\Services\Sales\SaleReturnService;
use App\Services\Sales\SaleService;
use Database\Seeders\RolesAndPermissionsSeeder as Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AuthenticatesApi;
use Tests\Concerns\BuildsCatalog;
use Tests\TestCase;

/**
 * يوم عمل كامل بتاريخ 2026-11-29 (توقيت المحل Asia/Hebron = UTC+2):
 *  بيع نقدي طماطم 10 كغم = 50 (تكلفة 30)، بيع آجل خيار 5 كغم = 20 (تكلفة 10)، سداد 15،
 *  مرتجع طماطم 2 كغم نقداً = 10 (تكلفة 6)، تالف طماطم 1 كغم = 3، مصروف كهرباء 7، تغيير سعر الطماطم 5 ← 6.
 *
 *  صافي المبيعات 60، COGS 34، الربح الإجمالي 26، صافي الربح 26 − 3 − 7 = 16.
 */
class ReportsTest extends TestCase
{
    use AuthenticatesApi, BuildsCatalog, RefreshDatabase;

    private User $manager;

    private Device $device;

    private Product $tomato;

    private Product $cucumber;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBasics();
        $this->travelTo('2026-11-29 10:00:00'); // 12:00 بتوقيت المحل

        $this->manager = $this->admin();
        $this->device = $this->deviceFor($this->manager);
        $this->tomato = $this->product('طماطم', '5.00', '3.00');
        $this->cucumber = $this->product('خيار', '4.00', '2.00');
        $this->stockIn($this->tomato, '100', '3.00');
        $this->stockIn($this->cucumber, '50', '2.00');

        $this->buildDay();
    }

    private function buildDay(): void
    {
        $customer = $this->customer();
        $cash = $this->sell($this->tomato, '10', '50');
        $this->sell($this->cucumber, '5', null, $customer->id);

        app(PaymentService::class)->receiveFromCustomer($this->manager, $this->device, $customer, '15', $this->cashMethod());

        app(SaleReturnService::class)->create($this->manager, $this->device, $cash,
            [['sale_item_id' => $cash->items()->value('id'), 'quantity' => '2', 'condition' => 'resellable']], 'غير طازج', 'cash');

        app(WastageService::class)->record($this->manager, $this->device, $this->tomato, '1', WastageReason::Overripe);

        app(ExpenseService::class)->create($this->manager, $this->device,
            ExpenseCategory::where('name_ar', 'الكهرباء')->sole(), '7', $this->cashMethod());

        app(PriceService::class)->apply($this->manager,
            [new PriceChangeItem($this->unitOf($this->tomato)->id, PriceType::Sale, '6.00')], reason: 'ارتفاع السوق');
    }

    /** بيع بعد منتصف الليل بتوقيت المحل: 22:30 UTC = 00:30 يوم 30. */
    private function sellAfterMidnight(): void
    {
        $this->travelTo('2026-11-29 22:30:00');
        $this->sell($this->cucumber, '1', '4');
    }

    private function sell(Product $product, string $kg, ?string $paid, ?int $customerId = null): Sale
    {
        return app(SaleService::class)->create($this->manager, $this->device, new SaleInput(
            items: [new SaleItemInput($this->unitOf($product)->id, $kg)],
            payments: $paid === null ? [] : [new SalePaymentInput($this->cashMethod()->id, $paid)],
            customerId: $customerId,
        ));
    }

    private function asManager(): void
    {
        $this->actingAsDevice($this->manager);
    }

    #[Test]
    public function profit_and_loss_follows_the_formula_in_the_requirements(): void
    {
        $this->asManager();

        $this->getJson('/api/v1/reports/profit-loss?from=2026-11-29&to=2026-11-29')
            ->assertOk()
            ->assertJsonPath('meta.report', 'profit-loss')
            ->assertJsonPath('meta.period.timezone', 'Asia/Hebron')
            ->assertJsonPath('data.invoices_count', 2)
            ->assertJsonPath('data.sales_total', '70.00')
            ->assertJsonPath('data.returns_total', '10.00')
            ->assertJsonPath('data.net_sales', '60.00')
            ->assertJsonPath('data.cogs', '34.00')
            ->assertJsonPath('data.gross_profit', '26.00')
            ->assertJsonPath('data.wastage_cost', '3.00')
            ->assertJsonPath('data.expenses_total', '7.00')
            ->assertJsonPath('data.expenses_by_category.0.category_name_ar', 'الكهرباء')
            ->assertJsonPath('data.cash_differences', '0.00')
            ->assertJsonPath('data.net_profit', '16.00')
            ->assertJsonPath('data.balances.receivables', '5.00')
            ->assertJsonPath('data.balances.stock_value', '363.00'); // طماطم 91 × 3 + خيار 45 × 2
    }

    #[Test]
    public function the_stock_value_is_quantity_times_average_cost(): void
    {
        // طماطم: 100 − 10 + 2 − 1 = 91 × 3 = 273 ، خيار: 50 − 5 = 45 × 2 = 90 ← 363
        $this->asManager();
        $this->getJson('/api/v1/reports/stock-value')
            ->assertOk()
            ->assertJsonPath('data.totals.products_count', 2)
            ->assertJsonPath('data.totals.stock_value', '363.00');
    }

    #[Test]
    public function a_sale_after_local_midnight_belongs_to_the_next_day(): void
    {
        $this->sellAfterMidnight();
        $this->asManager();

        $days = $this->getJson('/api/v1/reports/sales-daily?from=2026-11-29&to=2026-11-30')
            ->assertOk()
            ->assertJsonCount(2, 'data.days')
            ->assertJsonPath('data.totals.invoices_count', 3)
            ->assertJsonPath('data.totals.sales_total', '74.00')
            ->assertJsonPath('data.totals.net_sales', '64.00')
            ->json('data.days');

        $this->assertSame(['2026-11-29', 2, '70.00', '60.00', '26.00'], [$days[0]['date'], $days[0]['invoices_count'], $days[0]['sales_total'], $days[0]['net_sales'], $days[0]['gross_profit']]);
        $this->assertSame(['2026-11-30', 1, '4.00', '2.00'], [$days[1]['date'], $days[1]['invoices_count'], $days[1]['sales_total'], $days[1]['gross_profit']]);
        $this->assertSame('35.00', $days[0]['average_invoice']);

        $this->getJson('/api/v1/reports/profit-loss?from=2026-11-29&to=2026-11-29')->assertJsonPath('data.net_profit', '16.00');
    }

    #[Test]
    public function sales_by_product_nets_returns_and_sorts_both_ways(): void
    {
        $this->asManager();

        $top = $this->getJson('/api/v1/reports/sales-by-product?from=2026-11-29&to=2026-11-29')
            ->assertOk()
            ->assertJsonCount(2, 'data.rows')
            ->assertJsonPath('data.totals.revenue', '60.00')
            ->assertJsonPath('data.totals.profit', '26.00')
            ->json('data.rows.0');

        $this->assertSame(['طماطم', '8.000', '2.000', '40.00', '24.00', '16.00', '40.00'],
            [$top['product_name_ar'], $top['quantity'], $top['returned_quantity'], $top['revenue'], $top['cogs'], $top['profit'], $top['margin_percent']]);

        $this->getJson('/api/v1/reports/sales-by-product?from=2026-11-29&to=2026-11-29&sort=profit&direction=asc&limit=1')
            ->assertOk()
            ->assertJsonCount(1, 'data.rows')
            ->assertJsonPath('data.rows.0.product_name_ar', 'خيار')
            ->assertJsonPath('data.rows.0.profit', '10.00');

        $this->getJson('/api/v1/reports/sales-by-category?from=2026-11-29&to=2026-11-29')
            ->assertOk()
            ->assertJsonPath('data.rows.0.category_name_ar', 'خضروات')
            ->assertJsonPath('data.rows.0.revenue', '60.00')
            ->assertJsonPath('data.rows.0.share_percent', '100.00');
    }

    #[Test]
    public function debts_wastage_price_changes_and_expenses(): void
    {
        $this->asManager();

        $this->getJson('/api/v1/reports/customer-debts')
            ->assertOk()
            ->assertJsonPath('data.totals.customers_count', 1)
            ->assertJsonPath('data.totals.total_debt', '5.00')
            ->assertJsonPath('data.rows.0.name', 'أبو محمد');

        $this->getJson('/api/v1/reports/supplier-debts')->assertOk()->assertJsonPath('data.totals.total_debt', '0.00');

        $this->getJson('/api/v1/reports/wastage?from=2026-11-29&to=2026-11-29')
            ->assertOk()
            ->assertJsonPath('data.totals.total_cost', '3.00')
            ->assertJsonPath('data.totals.percent_of_cost_of_sales', '7.50') // 3 ÷ 40
            ->assertJsonPath('data.by_reason.0.reason_ar', 'نضج زائد')
            ->assertJsonPath('data.by_product.0.quantity', '1.000');

        $this->getJson('/api/v1/reports/price-changes?from=2026-11-29&to=2026-11-29')
            ->assertOk()
            ->assertJsonPath('data.totals.changes_count', 1)
            ->assertJsonPath('data.totals.increases', 1)
            ->assertJsonPath('data.rows.0.old_price', '5.00')
            ->assertJsonPath('data.rows.0.new_price', '6.00')
            ->assertJsonPath('data.rows.0.change_percent', '20.00')
            ->assertJsonPath('data.rows.0.reason', 'ارتفاع السوق');

        $this->getJson('/api/v1/reports/expenses?from=2026-11-29&to=2026-11-29')
            ->assertOk()
            ->assertJsonPath('data.totals.total', '7.00')
            ->assertJsonPath('data.by_day.0.total', '7.00')
            ->assertJsonPath('data.items.0.category_name_ar', 'الكهرباء');

        $this->getJson('/api/v1/reports/purchases?from=2026-11-29&to=2026-11-29')
            ->assertOk()
            ->assertJsonPath('data.totals.invoices_count', 0);
    }

    #[Test]
    public function cash_flow_rebuilds_opening_and_closing_balances(): void
    {
        $this->sellAfterMidnight(); // +4 بعد الفترة، يجب ألا يدخل في رصيد الإغلاق
        $this->asManager();

        $drawer = collect($this->getJson('/api/v1/reports/cash-flow?from=2026-11-29&to=2026-11-29')->assertOk()->json('data.accounts'))
            ->firstWhere('type', 'cash');

        // داخل: 50 بيع + 15 سداد ، خارج: 10 مرتجع + 7 مصروف
        $this->assertSame(['0.00', '65.00', '17.00', '48.00'],
            [$drawer['opening_balance'], $drawer['total_in'], $drawer['total_out'], $drawer['closing_balance']]);

        $next = collect($this->getJson('/api/v1/reports/cash-flow?from=2026-11-30&to=2026-11-30')->json('data.accounts'))->firstWhere('type', 'cash');
        $this->assertSame(['48.00', '4.00', '52.00'], [$next['opening_balance'], $next['total_in'], $next['closing_balance']]);
    }

    #[Test]
    public function the_dashboard_shows_today_by_permission(): void
    {
        $this->asManager();
        $this->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('data.date', '2026-11-29')
            ->assertJsonPath('data.today.invoices_count', 2)
            ->assertJsonPath('data.today.net_sales', '60.00')
            ->assertJsonPath('data.today.net_profit', '16.00')
            ->assertJsonPath('data.today.cash_collected', '65.00')
            ->assertJsonPath('data.today.collected_debt', '15.00')
            ->assertJsonPath('data.today.new_debt', '20.00')
            ->assertJsonPath('data.today.vs_yesterday.net_sales_change_percent', null)
            ->assertJsonCount(7, 'data.last_7_days')
            ->assertJsonPath('data.last_7_days.6.net_sales', '60.00')
            ->assertJsonPath('data.top_products_today.0.product_name_ar', 'طماطم')
            ->assertJsonPath('data.balances.receivables', '5.00')
            ->assertJsonPath('data.stock_alerts.products_count', 2)
            ->assertJsonMissingPath('data.stock_alerts.stock_value');

        $this->actingAsRole(Roles::CASHIER);
        $this->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('data.my_sales_today.invoices_count', 0)
            ->assertJsonPath('data.open_shift', null)
            ->assertJsonMissingPath('data.today')
            ->assertJsonMissingPath('data.stock_alerts');

        $this->actingAsRole(Roles::INVENTORY_MANAGER);
        $this->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonMissingPath('data.today')
            ->assertJsonPath('data.stock_alerts.products_count', 2);
    }

    #[Test]
    public function reports_are_guarded_by_permission(): void
    {
        $this->actingAsRole(Roles::CASHIER);
        foreach (['profit-loss', 'sales-daily', 'customer-debts', 'cash-flow', 'wastage', 'stock-value'] as $report) {
            $this->getJson("/api/v1/reports/{$report}")->assertForbidden();
        }

        $this->actingAsRole(Roles::INVENTORY_MANAGER);
        $this->getJson('/api/v1/reports/profit-loss')->assertForbidden();
        $this->getJson('/api/v1/reports/wastage')->assertOk();
        $this->getJson('/api/v1/reports/price-changes')->assertOk();
        $this->getJson('/api/v1/reports/stock-value')
            ->assertOk()
            ->assertJsonPath('data.totals.products_count', 2)
            ->assertJsonMissingPath('data.totals.stock_value')
            ->assertJsonMissingPath('data.categories.0.stock_value');
    }

    #[Test]
    public function the_period_is_validated(): void
    {
        $this->asManager();
        $this->getJson('/api/v1/reports/profit-loss?from=2026-11-30&to=2026-11-29')->assertStatus(422);
        $this->getJson('/api/v1/reports/profit-loss?from=2024-01-01&to=2026-11-29')->assertStatus(422);
        $this->getJson('/api/v1/reports/profit-loss?from=29-11-2026')->assertStatus(422)->assertJsonValidationErrors('from');

        // بدون تاريخ = اليوم
        $this->getJson('/api/v1/reports/profit-loss')
            ->assertOk()
            ->assertJsonPath('meta.period.from', '2026-11-29')
            ->assertJsonPath('data.net_profit', '16.00');
    }
}
