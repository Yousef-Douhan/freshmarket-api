<?php

namespace Tests\Feature\Sales;

use App\Enums\DiscountType;
use App\Enums\PaymentStatus;
use App\Enums\PriceType;
use App\Exceptions\BusinessRuleException;
use App\Models\CashAccount;
use App\Models\CashMovement;
use App\Models\Device;
use App\Models\PartyLedgerEntry;
use App\Models\Payment;
use App\Models\Sale;
use App\Models\StockLevel;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\User;
use App\Services\Payments\PaymentService;
use App\Services\Pricing\PriceChangeItem;
use App\Services\Pricing\PriceService;
use App\Services\Sales\SaleInput;
use App\Services\Sales\SaleItemInput;
use App\Services\Sales\SalePaymentInput;
use App\Services\Sales\SaleService;
use Database\Seeders\RolesAndPermissionsSeeder as Roles;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AuthenticatesApi;
use Tests\Concerns\BuildsCatalog;
use Tests\TestCase;

class SaleServiceTest extends TestCase
{
    use AuthenticatesApi, BuildsCatalog, RefreshDatabase;

    private User $cashier;

    private Device $device;

    private SaleService $sales;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBasics();
        $this->admin();

        $this->cashier = $this->userWithRole(Roles::CASHIER);
        $this->device = $this->deviceFor($this->cashier);
        $this->sales = app(SaleService::class);
        $this->travelTo('2026-11-29 10:00:00');
    }

    #[Test]
    public function a_cash_sale_to_a_walk_in_customer_moves_stock_and_cash_only(): void
    {
        $tomato = $this->product('طماطم', '5.00', '3.00');
        $this->stockIn($tomato, '50', '3.00');

        $sale = $this->sell([$this->line($tomato, '2.350')], paid: '11.75');

        $this->assertSame('A01-2611-000001', $sale->invoice_no);
        $this->assertSame('11.75', $sale->total);
        $this->assertSame(PaymentStatus::Paid, $sale->payment_status);
        $this->assertSame('0.00', $sale->balance_due);
        $this->assertSame('7.05', $sale->cost_total);
        $this->assertSame('47.650', StockLevel::where('product_id', $tomato->id)->value('quantity'));
        $this->assertSame('11.75', CashAccount::where('type', 'cash')->value('balance'));
        $this->assertSame(0, PartyLedgerEntry::count(), 'العميل النقدي لا يملك حساباً في دفتر الذمم');
    }

    #[Test]
    public function the_debt_example_from_the_requirements(): void
    {
        // اشترى بـ 100، دفع 40، بقي 60. بعد أسبوع دفع 30، بقي 30.
        $apples = $this->product('تفاح', '10.00', '6.00');
        $this->stockIn($apples, '100', '6.00');
        $customer = $this->customer();

        $sale = $this->sell([$this->line($apples, '10')], paid: '40', customer: $customer->id);

        $this->assertSame('100.00', $sale->total);
        $this->assertSame('40.00', $sale->paid_amount);
        $this->assertSame('60.00', $sale->balance_due);
        $this->assertSame(PaymentStatus::Partial, $sale->payment_status);
        $this->assertSame('60.00', $customer->fresh()->balance);

        $this->travel(7)->days();
        app(PaymentService::class)->receiveFromCustomer($this->cashier, $this->device, $customer->fresh(), '30', $this->cashMethod());

        $sale->refresh();
        $this->assertSame('70.00', $sale->paid_amount);
        $this->assertSame('30.00', $sale->balance_due);
        $this->assertSame('30.00', $customer->fresh()->balance);
        $this->assertSame('100.00', $customer->fresh()->total_purchases);
        $this->assertSame('70.00', $customer->fresh()->total_paid);

        // الدفعات سجلات مستقلة، والدفتر يحفظ كل حركة برصيدها بعدها
        $this->assertSame(2, Payment::where('customer_id', $customer->id)->count());
        $this->assertSame(
            [['100.00', '0.00', '100.00'], ['0.00', '40.00', '60.00'], ['0.00', '30.00', '30.00']],
            PartyLedgerEntry::where('customer_id', $customer->id)->orderBy('id')->get()
                ->map(fn ($e) => [$e->debit, $e->credit, $e->balance_after])->all(),
        );
        $this->assertSame('70.00', CashAccount::where('type', 'cash')->value('balance'));
    }

    #[Test]
    public function the_invoice_keeps_its_price_after_the_product_price_changes(): void
    {
        // مثال المتطلبات: الطماطم 5 اليوم و7 غداً، وفاتورة اليوم تبقى بـ 5
        $tomato = $this->product('طماطم', '5.00', '3.00');
        $this->stockIn($tomato, '50', '3.00');

        $this->travel(1)->minutes();
        $sale = $this->sell([$this->line($tomato, '1')], paid: '5');

        $this->travel(1)->days();
        app(PriceService::class)->apply(User::role(Roles::ADMIN)->first(), [
            new PriceChangeItem($this->unitOf($tomato)->id, PriceType::Sale, '7.00'),
        ]);

        $item = $sale->fresh()->items->sole();
        $this->assertSame('5.00', $item->list_price);
        $this->assertSame('5.00', $item->unit_price);
        $this->assertSame('5.00', $item->line_total);
        $this->assertSame('طماطم', $item->product_name_ar);
        $this->assertNotNull($item->price_history_id);

        $this->travel(1)->minutes();
        $tomorrow = $this->sell([$this->line($tomato, '1')], paid: '7');
        $this->assertSame('7.00', $tomorrow->items->sole()->unit_price);
    }

    #[Test]
    public function selling_a_box_deducts_its_weight_in_kilograms(): void
    {
        $tomato = $this->product('طماطم', '5.00', '3.00', boxPrice: '45.00');
        $this->stockIn($tomato, '50', '3.00');

        $sale = $this->sell([$this->line($tomato, '2', Unit::BOX)], paid: '90');

        $item = $sale->items->sole();
        $this->assertSame('BOX', $item->unit_code);
        $this->assertSame('20.000', $item->base_quantity);
        $this->assertSame('60.00', $item->line_cost);
        $this->assertSame('30.000', StockLevel::where('product_id', $tomato->id)->value('quantity'));
    }

    #[Test]
    public function a_walk_in_customer_cannot_buy_on_credit(): void
    {
        $tomato = $this->product('طماطم', '5.00');

        $this->expectException(BusinessRuleException::class);
        $this->sell([$this->line($tomato, '2')], paid: '5');
    }

    #[Test]
    public function paying_more_than_the_total_is_rejected(): void
    {
        $tomato = $this->product('طماطم', '5.00');

        $this->expectException(BusinessRuleException::class);
        $this->sell([$this->line($tomato, '1')], paid: '10');
    }

    #[Test]
    public function the_credit_limit_blocks_an_online_sale_but_only_flags_an_offline_one(): void
    {
        $apples = $this->product('تفاح', '10.00');
        $customer = $this->customer(limit: '50');

        $this->assertThrows(fn () => $this->sell([$this->line($apples, '6')], customer: $customer->id), BusinessRuleException::class);
        $this->assertSame(0, Sale::count(), 'لا شيء يُحفظ عند الرفض');

        $sale = $this->sell([$this->line($apples, '6')], customer: $customer->id, offline: true);
        $this->assertTrue($sale->review_required);
        $this->assertSame('credit_limit_exceeded', $sale->review_reasons[0]['code']);
        $this->assertSame('60.00', $customer->fresh()->balance);
    }

    #[Test]
    public function a_special_price_needs_a_reason_and_manager_approval(): void
    {
        $tomato = $this->product('طماطم', '5.00');
        $this->stockIn($tomato, '10', '3.00');
        $special = fn (?string $reason) => new SaleItemInput($this->unitOf($tomato)->id, '2', '4.00', $reason);

        $this->assertThrows(fn () => $this->sell([$special(null)], paid: '8'), BusinessRuleException::class);
        $this->assertThrows(fn () => $this->sell([$special('عميل جملة')], paid: '8'), AuthorizationException::class);

        $manager = User::role(Roles::ADMIN)->first();
        $sale = $this->sell([$special('عميل جملة')], paid: '8', approvedBy: $manager->id);

        $item = $sale->items->sole();
        $this->assertTrue($item->price_overridden);
        $this->assertSame('5.00', $item->list_price);
        $this->assertSame('4.00', $item->unit_price);
        $this->assertSame($manager->id, $item->override_approved_by);
    }

    #[Test]
    public function an_invoice_discount_is_spread_over_the_lines_to_the_last_agora(): void
    {
        $tomato = $this->product('طماطم', '5.00');
        $cucumber = $this->product('خيار', '3.33');

        $sale = $this->sell(
            [$this->line($tomato, '1'), $this->line($cucumber, '1')],
            paid: '7.33',
            discountType: DiscountType::Amount,
            discount: '1.00',
        );

        $this->assertSame('8.33', $sale->subtotal);
        $this->assertSame('1.00', $sale->discount_amount);
        $this->assertSame('7.33', $sale->total);
        $this->assertSame(['0.61', '0.39'], $sale->items->sortBy('id')->pluck('invoice_discount_share')->values()->all());
    }

    #[Test]
    public function a_piece_unit_does_not_accept_fractions(): void
    {
        $lettuce = $this->product('خس', '2.00', baseUnit: Unit::PIECE);

        $this->expectException(BusinessRuleException::class);
        $this->sell([$this->line($lettuce, '1.5', Unit::PIECE)], paid: '3');
    }

    #[Test]
    public function the_same_sale_sent_twice_is_recorded_once(): void
    {
        $tomato = $this->product('طماطم', '5.00');
        $uuid = (string) Str::uuid();

        $first = $this->sell([$this->line($tomato, '1')], paid: '5', uuid: $uuid);
        $second = $this->sell([$this->line($tomato, '1')], paid: '5', uuid: $uuid);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Sale::count());
        $this->assertSame(1, StockMovement::where('source_type', 'sale')->count());
        $this->assertSame(1, CashMovement::count());
    }

    #[Test]
    public function an_offline_invoice_keeps_its_device_number_and_flags_a_stale_price(): void
    {
        $tomato = $this->product('طماطم', '5.00');
        $this->travel(1)->hours();
        app(PriceService::class)->apply(User::role(Roles::ADMIN)->first(), [
            new PriceChangeItem($this->unitOf($tomato)->id, PriceType::Sale, '6.00'),
        ]);

        // الجهاز باع دون إنترنت بالسعر القديم المحفوظ عنده
        $sale = $this->sales->create($this->cashier, $this->device, new SaleInput(
            items: [new SaleItemInput($this->unitOf($tomato)->id, '1', listPrice: '5.00')],
            payments: [new SalePaymentInput($this->cashMethod()->id, '5.00')],
            uuid: (string) Str::uuid(),
            invoiceNo: 'A01-2611-000042',
            soldAt: now()->addMinutes(5),
            createdOffline: true,
        ));

        $this->assertSame('A01-2611-000042', $sale->invoice_no);
        $this->assertSame('5.00', $sale->total, 'العميل دفع 5 فعلاً: الفاتورة تُقبل بسعرها');
        $this->assertTrue($sale->review_required);
        $this->assertSame('stale_price', $sale->review_reasons[0]['code']);

        // الرقم التالي على الخادم لا يتصادم مع رقم الجهاز
        $next = $this->sell([$this->line($tomato, '1')], paid: '6');
        $this->assertSame('A01-2611-000043', $next->invoice_no);
    }

    #[Test]
    public function an_invoice_number_from_another_device_is_rejected(): void
    {
        $tomato = $this->product('طماطم', '5.00');

        $this->expectException(BusinessRuleException::class);
        $this->sales->create($this->cashier, $this->device, new SaleInput(
            items: [$this->line($tomato, '1')],
            payments: [new SalePaymentInput($this->cashMethod()->id, '5.00')],
            invoiceNo: 'B07-2611-000001',
            createdOffline: true,
        ));
    }

    private function line($product, string $qty, string $unit = Unit::KG): SaleItemInput
    {
        return new SaleItemInput($this->unitOf($product, $unit)->id, $qty);
    }

    private function sell(
        array $items,
        string $paid = '0',
        ?int $customer = null,
        bool $offline = false,
        ?int $approvedBy = null,
        ?string $uuid = null,
        DiscountType $discountType = DiscountType::None,
        string $discount = '0',
    ): Sale {
        return $this->sales->create($this->cashier, $this->device, new SaleInput(
            items: $items,
            payments: $paid === '0' ? [] : [new SalePaymentInput($this->cashMethod()->id, $paid)],
            customerId: $customer,
            discountType: $discountType,
            discountValue: $discount,
            uuid: $uuid,
            createdOffline: $offline,
            approvedBy: $approvedBy,
        ));
    }
}
