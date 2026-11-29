<?php

namespace Tests\Feature\Sales;

use App\Enums\DiscountType;
use App\Exceptions\BusinessRuleException;
use App\Models\CashAccount;
use App\Models\Customer;
use App\Models\Device;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockLevel;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Payments\PaymentService;
use App\Services\Sales\SaleInput;
use App\Services\Sales\SaleItemInput;
use App\Services\Sales\SalePaymentInput;
use App\Services\Sales\SaleReturnService;
use App\Services\Sales\SaleService;
use App\Services\Sales\SaleVoidService;
use Database\Seeders\RolesAndPermissionsSeeder as Roles;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AuthenticatesApi;
use Tests\Concerns\BuildsCatalog;
use Tests\TestCase;

class SaleVoidAndReturnTest extends TestCase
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
    }

    // ───────── الإلغاء ─────────

    #[Test]
    public function voiding_a_cash_sale_restores_stock_and_refunds_the_cash(): void
    {
        $sale = $this->sell('10', paid: '50');
        $this->assertSame('50.00', $this->cashBalance());

        $voided = $this->void($sale, 'cash');

        $this->assertTrue($voided->isVoided());
        $this->assertSame('خطأ في الإدخال', $voided->void_reason);
        $this->assertSame('100.000', $this->stock());
        $this->assertSame('0.00', $this->cashBalance());

        $back = StockMovement::where('movement_type', 'sale_void')->sole();
        $this->assertSame('3.0000', $back->unit_cost, 'المخزون يعود بالتكلفة الأصلية');
    }

    #[Test]
    public function voiding_a_partly_paid_credit_sale_with_cash_refund_clears_the_customer(): void
    {
        $customer = $this->customer();
        $sale = $this->sell('20', paid: '40', customer: $customer); // 100، دفع 40

        $this->void($sale, 'cash');

        $this->assertSame('0.00', $customer->fresh()->balance);
        $this->assertSame('0.00', $this->cashBalance());
        $this->assertSame('0.00', $customer->fresh()->total_purchases);
        $this->assertSame('0.00', $customer->fresh()->total_paid);
    }

    #[Test]
    public function voiding_with_account_refund_leaves_the_paid_amount_as_customer_credit(): void
    {
        $customer = $this->customer();
        $sale = $this->sell('20', paid: '40', customer: $customer);

        $this->void($sale, 'account');

        $this->assertSame('-40.00', $customer->fresh()->balance);
        $this->assertSame('40.00', $this->cashBalance(), 'المال بقي في الصندوق كرصيد للعميل');
    }

    #[Test]
    public function a_voided_sale_is_ignored_by_later_payments(): void
    {
        $customer = $this->customer();
        $voided = $this->sell('2', customer: $customer); // 10 دين
        $this->void($voided, 'account');
        $open = $this->sell('4', customer: $customer); // 20 دين

        app(PaymentService::class)->receiveFromCustomer($this->manager, $this->device, $customer->fresh(), '20', $this->cashMethod());

        $this->assertSame('0.00', $open->fresh()->balance_due);
        $this->assertSame('10.00', $voided->fresh()->balance_due, 'الفاتورة الملغاة لا تُوزَّع عليها دفعات');
    }

    #[Test]
    public function a_sale_cannot_be_voided_twice_or_by_a_cashier_or_to_a_walk_in_account(): void
    {
        $sale = $this->sell('1', paid: '5');

        $cashier = $this->userWithRole(Roles::CASHIER);
        $this->assertThrows(fn () => app(SaleVoidService::class)->void($cashier, $this->device, $sale, 'x'), AuthorizationException::class);
        $this->assertThrows(fn () => $this->void($sale, 'account'), BusinessRuleException::class);

        $this->void($sale, 'cash');
        $this->assertThrows(fn () => $this->void($sale->fresh(), 'cash'), BusinessRuleException::class);
        $this->assertSame(1, StockMovement::where('movement_type', 'sale_void')->count());
    }

    // ───────── المرتجعات ─────────

    #[Test]
    public function a_partial_return_on_a_paid_cash_sale_refunds_cash_and_restocks(): void
    {
        $sale = $this->sell('10', paid: '50');
        $item = $sale->items->sole();

        $return = $this->returnItems($sale, [['sale_item_id' => $item->id, 'quantity' => '3', 'condition' => 'resellable']]);

        $this->assertSame('15.00', $return->total);
        $this->assertSame('0.00', $return->applied_to_due);
        $this->assertSame('15.00', $return->refunded_amount);
        $this->assertMatchesRegularExpression('/^RT-A\d{2}-2611-\d{6}$/', $return->return_no);
        $this->assertSame('93.000', $this->stock());
        $this->assertSame('35.00', $this->cashBalance());

        $sale->refresh();
        $this->assertSame('15.00', $sale->returned_amount);
        $this->assertSame('35.00', $sale->paid_amount);
        $this->assertSame('0.00', $sale->balance_due);
        $this->assertSame('3.000', $item->fresh()->returned_quantity);
    }

    #[Test]
    public function a_return_on_an_unpaid_credit_sale_reduces_the_debt_without_cash(): void
    {
        $customer = $this->customer();
        $sale = $this->sell('20', paid: '40', customer: $customer); // متبقٍ 60

        $return = $this->returnItems($sale, [['sale_item_id' => $sale->items->sole()->id, 'quantity' => '6', 'condition' => 'resellable']], 'account');

        $this->assertSame('30.00', $return->applied_to_due);
        $this->assertSame('0.00', $return->refunded_amount);
        $this->assertSame('30.00', $sale->fresh()->balance_due);
        $this->assertSame('30.00', $customer->fresh()->balance);
        $this->assertSame('40.00', $this->cashBalance());
    }

    #[Test]
    public function a_return_larger_than_the_debt_refunds_only_the_excess(): void
    {
        $customer = $this->customer();
        $sale = $this->sell('20', paid: '80', customer: $customer); // متبقٍ 20

        $return = $this->returnItems($sale, [['sale_item_id' => $sale->items->sole()->id, 'quantity' => '10', 'condition' => 'resellable']]);

        $this->assertSame('50.00', $return->total);
        $this->assertSame('20.00', $return->applied_to_due);
        $this->assertSame('30.00', $return->refunded_amount);
        $this->assertSame('0.00', $sale->fresh()->balance_due);
        $this->assertSame('0.00', $customer->fresh()->balance);
        $this->assertSame('50.00', $this->cashBalance());
    }

    #[Test]
    public function damaged_goods_come_back_and_leave_as_wastage(): void
    {
        $sale = $this->sell('10', paid: '50');

        $this->returnItems($sale, [['sale_item_id' => $sale->items->sole()->id, 'quantity' => '2', 'condition' => 'damaged']]);

        $this->assertSame('90.000', $this->stock(), 'التالف لا يعود للبيع');
        $wastage = StockMovement::where('movement_type', 'wastage')->sole();
        $this->assertSame('-2.000', $wastage->quantity);
        $this->assertSame('-6.00', $wastage->total_cost);
    }

    #[Test]
    public function a_return_uses_the_net_price_after_the_invoice_discount(): void
    {
        // 10 كغم × 5 = 50، خصم 10% = 45؛ السعر الصافي 4.50
        $sale = app(SaleService::class)->create($this->manager, $this->device, new SaleInput(
            items: [new SaleItemInput($this->unitOf($this->tomato)->id, '10')],
            payments: [new SalePaymentInput($this->cashMethod()->id, '45')],
            discountType: DiscountType::Percent,
            discountValue: '10',
        ));

        $item = $sale->items->sole();
        $first = $this->returnItems($sale, [['sale_item_id' => $item->id, 'quantity' => '3', 'condition' => 'resellable']]);
        $rest = $this->returnItems($sale->fresh(), [['sale_item_id' => $item->id, 'quantity' => '7', 'condition' => 'resellable']]);

        $this->assertSame('13.50', $first->total);
        $this->assertSame('31.50', $rest->total);
        $this->assertSame('0.00', $this->cashBalance(), 'إرجاع كل الكمية يرد كل المدفوع بالضبط');
    }

    #[Test]
    public function returning_more_than_was_sold_is_rejected(): void
    {
        $sale = $this->sell('5', paid: '25');
        $itemId = $sale->items->sole()->id;

        $this->returnItems($sale, [['sale_item_id' => $itemId, 'quantity' => '4', 'condition' => 'resellable']]);

        $this->assertThrows(
            fn () => $this->returnItems($sale->fresh(), [['sale_item_id' => $itemId, 'quantity' => '2', 'condition' => 'resellable']]),
            BusinessRuleException::class,
        );
    }

    #[Test]
    public function a_sale_with_a_return_cannot_be_voided(): void
    {
        $sale = $this->sell('5', paid: '25');
        $this->returnItems($sale, [['sale_item_id' => $sale->items->sole()->id, 'quantity' => '1', 'condition' => 'resellable']]);

        $this->expectException(BusinessRuleException::class);
        $this->void($sale->fresh(), 'cash');
    }

    // ───────── API ─────────

    #[Test]
    public function the_api_voids_and_returns_with_permissions(): void
    {
        $sale = $this->sell('10', paid: '50');
        $other = $this->sell('4', paid: '20');

        $this->actingAsRole(Roles::CASHIER);
        $this->postJson("/api/v1/sales/{$sale->id}/void", ['reason' => 'خطأ', 'refund_method' => 'cash'])->assertForbidden();
        $this->postJson("/api/v1/sales/{$sale->id}/returns", [
            'reason' => 'غير طازج', 'refund_method' => 'cash',
            'items' => [['sale_item_id' => $sale->items->sole()->id, 'quantity' => '1', 'condition' => 'damaged']],
        ])->assertForbidden();

        $this->actingAsDevice($this->manager);
        $this->postJson("/api/v1/sales/{$sale->id}/returns", [
            'reason' => 'غير طازج', 'refund_method' => 'cash',
            'items' => [['sale_item_id' => $sale->items->sole()->id, 'quantity' => '2', 'condition' => 'damaged']],
        ])->assertCreated()
            ->assertJsonPath('data.total', '10.00')
            ->assertJsonPath('data.sale.returned_amount', '10.00');

        $this->postJson("/api/v1/sales/{$other->id}/void", ['reason' => 'خطأ في الإدخال', 'refund_method' => 'cash'])
            ->assertOk()
            ->assertJsonPath('data.status', 'voided');

        $this->getJson("/api/v1/sales/{$sale->id}")->assertOk()->assertJsonCount(1, 'data.returns');
    }

    private function sell(string $kg, string $paid = '0', ?Customer $customer = null): Sale
    {
        return app(SaleService::class)->create($this->manager, $this->device, new SaleInput(
            items: [new SaleItemInput($this->unitOf($this->tomato)->id, $kg)],
            payments: $paid === '0' ? [] : [new SalePaymentInput($this->cashMethod()->id, $paid)],
            customerId: $customer?->id,
        ));
    }

    private function void(Sale $sale, string $method): Sale
    {
        return app(SaleVoidService::class)->void($this->manager, $this->device, $sale, 'خطأ في الإدخال', $method);
    }

    private function returnItems(Sale $sale, array $lines, string $method = 'cash')
    {
        return app(SaleReturnService::class)->create($this->manager, $this->device, $sale, $lines, 'غير طازج', $method);
    }

    private function stock(): string
    {
        return StockLevel::where('product_id', $this->tomato->id)->value('quantity');
    }

    private function cashBalance(): string
    {
        return CashAccount::where('type', 'cash')->value('balance');
    }
}
