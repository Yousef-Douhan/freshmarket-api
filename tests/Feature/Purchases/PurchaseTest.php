<?php

namespace Tests\Feature\Purchases;

use App\Enums\PriceChangeMethod;
use App\Exceptions\BusinessRuleException;
use App\Models\CashAccount;
use App\Models\Device;
use App\Models\PartyLedgerEntry;
use App\Models\PriceChangeBatch;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\StockBatch;
use App\Models\StockLevel;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use App\Services\Purchases\PurchaseInput;
use App\Services\Purchases\PurchaseItemInput;
use App\Services\Purchases\PurchaseService;
use App\Services\Purchases\PurchaseVoidService;
use App\Services\Sales\SalePaymentInput;
use App\Services\Suppliers\SupplierService;
use Database\Seeders\RolesAndPermissionsSeeder as Roles;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AuthenticatesApi;
use Tests\Concerns\BuildsCatalog;
use Tests\TestCase;

class PurchaseTest extends TestCase
{
    use AuthenticatesApi, BuildsCatalog, RefreshDatabase;

    private User $manager;

    private User $storekeeper;

    private Device $device;

    private Supplier $supplier;

    private Product $tomato;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBasics();
        $this->travelTo('2026-11-29 04:00:00');

        $this->manager = $this->admin();
        $this->storekeeper = $this->userWithRole(Roles::INVENTORY_MANAGER);
        $this->device = $this->deviceFor($this->storekeeper);
        $this->supplier = app(SupplierService::class)->create($this->manager, ['name' => 'سوق الجملة - أبو سالم']);
        $this->tomato = $this->product('طماطم', '5.00', '0', boxPrice: '45.00');
    }

    #[Test]
    public function the_morning_purchase_scenario_uc01(): void
    {
        // 5 صناديق × 10 كغم × 30 شيكل للصندوق = 150، دُفع 100 والباقي 50 دين للمورد
        $purchase = $this->buy([$this->line($this->tomato, '5', '30.00', Unit::BOX)], paid: '100');

        $this->assertSame('150.00', $purchase->total);
        $this->assertSame('100.00', $purchase->paid_amount);
        $this->assertSame('50.00', $purchase->balance_due);
        $this->assertSame('partial', $purchase->payment_status->value);
        $this->assertMatchesRegularExpression('/^PU-A\d{2}-2611-\d{6}$/', $purchase->purchase_no);

        $item = $purchase->items->sole();
        $this->assertSame('50.000', $item->base_quantity);
        $this->assertSame('3.0000', $item->landed_unit_cost);

        $level = StockLevel::where('product_id', $this->tomato->id)->sole();
        $this->assertSame('50.000', $level->quantity);
        $this->assertSame('3.0000', $level->avg_cost);

        $supplier = $this->supplier->fresh();
        $this->assertSame('50.00', $supplier->balance);
        $this->assertSame('150.00', $supplier->total_purchases);
        $this->assertSame('100.00', $supplier->total_paid);
        $this->assertSame('-100.00', CashAccount::where('type', 'cash')->value('balance'));
        $this->assertSame(
            [['0.00', '150.00', '150.00'], ['100.00', '0.00', '50.00']],
            PartyLedgerEntry::where('supplier_id', $this->supplier->id)->orderBy('id')->get()
                ->map(fn ($e) => [$e->debit, $e->credit, $e->balance_after])->all(),
        );
    }

    #[Test]
    public function discount_and_transport_are_spread_into_the_landed_cost(): void
    {
        $cucumber = $this->product('خيار', '4.00');

        // طماطم 10×3=30، خيار 20×2=40 ⇒ 70؛ خصم 7، نقل 14 ⇒ 77
        $purchase = $this->buy(
            [$this->line($this->tomato, '10', '3.00'), $this->line($cucumber, '20', '2.00')],
            discount: '7.00',
            extra: '14.00',
        );

        $this->assertSame('77.00', $purchase->total);
        $items = $purchase->items->keyBy('product_id');
        $this->assertSame(['3.00', '6.00', '3.3000'], [$items[$this->tomato->id]->discount_share, $items[$this->tomato->id]->extra_cost_share, $items[$this->tomato->id]->landed_unit_cost]);
        $this->assertSame(['4.00', '8.00', '2.2000'], [$items[$cucumber->id]->discount_share, $items[$cucumber->id]->extra_cost_share, $items[$cucumber->id]->landed_unit_cost]);
        $this->assertSame('3.3000', StockLevel::where('product_id', $this->tomato->id)->value('avg_cost'));
    }

    #[Test]
    public function a_purchase_updates_the_weighted_average_of_existing_stock(): void
    {
        $this->stockIn($this->tomato, '20', '2.50');

        $this->buy([$this->line($this->tomato, '5', '30.00', Unit::BOX)]);

        $this->assertSame('2.8571', StockLevel::where('product_id', $this->tomato->id)->value('avg_cost'));
    }

    #[Test]
    public function the_purchase_can_update_the_current_purchase_price_with_history(): void
    {
        $this->buy([$this->line($this->tomato, '5', '30.00', Unit::BOX)], updatePrices: true);

        $this->assertSame('30.00', $this->unitOf($this->tomato, Unit::BOX)->purchase_price);
        $this->assertSame(PriceChangeMethod::FromPurchase, PriceChangeBatch::latest('id')->first()->method);
    }

    #[Test]
    public function products_that_track_expiry_get_a_batch(): void
    {
        $this->tomato->update(['track_batches' => true, 'shelf_life_days' => 5]);

        $this->buy([$this->line($this->tomato, '2', '30.00', Unit::BOX)]);

        $batch = StockBatch::sole();
        $this->assertSame('20.000', $batch->remaining_qty);
        $this->assertSame('2026-12-04', $batch->expiry_date->toDateString());
        $this->assertSame($batch->id, StockMovement::where('movement_type', 'purchase')->sole()->batch_id);
    }

    #[Test]
    public function paying_more_than_the_total_or_without_permission_is_refused(): void
    {
        $this->assertThrows(fn () => $this->buy([$this->line($this->tomato, '1', '30.00', Unit::BOX)], paid: '31'), BusinessRuleException::class);

        $cashier = $this->userWithRole(Roles::CASHIER);
        $this->assertThrows(fn () => app(PurchaseService::class)->create($cashier, $this->device, new PurchaseInput(
            supplierId: $this->supplier->id,
            items: [$this->line($this->tomato, '1', '30.00', Unit::BOX)],
        )), AuthorizationException::class);

        $this->assertSame(0, Purchase::count());
    }

    #[Test]
    public function voiding_a_purchase_reverses_stock_supplier_and_cash(): void
    {
        $purchase = $this->buy([$this->line($this->tomato, '5', '30.00', Unit::BOX)], paid: '100');

        $this->assertThrows(fn () => app(PurchaseVoidService::class)->void($this->storekeeper, $this->device, $purchase, 'خطأ'), AuthorizationException::class);

        app(PurchaseVoidService::class)->void($this->manager, $this->device, $purchase, 'فاتورة مكررة', 'cash');

        $this->assertSame('voided', $purchase->fresh()->status);
        $this->assertSame('0.000', StockLevel::where('product_id', $this->tomato->id)->value('quantity'));
        $this->assertSame('0.00', $this->supplier->fresh()->balance);
        $this->assertSame('0.00', CashAccount::where('type', 'cash')->value('balance'));
    }

    #[Test]
    public function the_api_records_purchases_and_supplier_payments_with_permissions(): void
    {
        $box = $this->unitOf($this->tomato, Unit::BOX)->id;
        $payload = fn (string $qty) => [
            'supplier_id' => $this->supplier->id,
            'supplier_invoice_no' => 'INV-881',
            'items' => [['product_unit_id' => $box, 'quantity' => $qty, 'unit_cost' => '30.00']],
        ];

        $this->actingAsRole(Roles::CASHIER);
        $this->postJson('/api/v1/purchases', $payload('1'))->assertForbidden();
        $this->getJson('/api/v1/suppliers')->assertForbidden();

        $this->actingAsDevice($this->storekeeper);
        $first = $this->postJson('/api/v1/purchases', $payload('5'))->assertCreated()
            ->assertJsonPath('data.total', '150.00')
            ->assertJsonPath('data.supplier.name', 'سوق الجملة - أبو سالم')
            ->assertJsonPath('data.items.0.landed_unit_cost', '3.0000');
        $this->travel(1)->hours();
        $this->postJson('/api/v1/purchases', $payload('2'))->assertCreated(); // 60

        $this->postJson('/api/v1/supplier-payments', [
            'supplier_id' => $this->supplier->id, 'payment_method_id' => $this->cashMethod()->id, 'amount' => '100',
        ])->assertForbidden();

        $this->actingAsDevice($this->manager);
        $this->postJson('/api/v1/supplier-payments', [
            'supplier_id' => $this->supplier->id, 'payment_method_id' => $this->cashMethod()->id, 'amount' => '170',
        ])->assertCreated()
            ->assertJsonPath('data.direction', 'out')
            ->assertJsonPath('data.allocations.0.amount', '150.00')
            ->assertJsonPath('data.allocations.1.amount', '20.00');

        $this->assertSame('paid', Purchase::find($first->json('data.id'))->payment_status->value);
        $this->getJson('/api/v1/suppliers?with_balance=1')->assertOk()->assertJsonPath('meta.total_payable', '40.00');
        $this->getJson("/api/v1/suppliers/{$this->supplier->id}/statement?from=2026-11-01&to=2026-11-30")
            ->assertOk()
            ->assertJsonPath('data.total_credit', '210.00')
            ->assertJsonPath('data.total_debit', '170.00')
            ->assertJsonPath('data.closing_balance', '40.00');
    }

    private function line(Product $product, string $qty, string $cost, string $unit = Unit::KG): PurchaseItemInput
    {
        return new PurchaseItemInput($this->unitOf($product, $unit)->id, $qty, $cost);
    }

    private function buy(array $items, string $paid = '0', string $discount = '0', string $extra = '0', bool $updatePrices = false): Purchase
    {
        return app(PurchaseService::class)->create($this->storekeeper, $this->device, new PurchaseInput(
            supplierId: $this->supplier->id,
            items: $items,
            payments: $paid === '0' ? [] : [new SalePaymentInput($this->cashMethod()->id, $paid)],
            discountAmount: $discount,
            extraCosts: $extra,
            updatePurchasePrices: $updatePrices,
        ));
    }
}
