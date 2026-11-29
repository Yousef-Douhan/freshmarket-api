<?php

namespace Tests\Feature\Inventory;

use App\Enums\WastageReason;
use App\Models\Device;
use App\Models\Product;
use App\Models\StockBatch;
use App\Models\StockLevel;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\WastageRecord;
use App\Notifications\LowStockNotification;
use App\Services\Inventory\StockAdjustmentService;
use App\Services\Inventory\StockCountService;
use App\Services\Inventory\WastageService;
use App\Services\Sales\SaleInput;
use App\Services\Sales\SaleItemInput;
use App\Services\Sales\SaleReturnService;
use App\Services\Sales\SaleService;
use Database\Seeders\RolesAndPermissionsSeeder as Roles;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AuthenticatesApi;
use Tests\Concerns\BuildsCatalog;
use Tests\TestCase;

class InventoryControlTest extends TestCase
{
    use AuthenticatesApi, BuildsCatalog, RefreshDatabase;

    private User $manager;

    private User $storekeeper;

    private Device $device;

    private Product $tomato;

    private Product $banana;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBasics();
        $this->travelTo('2026-11-29 08:00:00');

        $this->manager = $this->admin();
        $this->storekeeper = $this->userWithRole(Roles::INVENTORY_MANAGER);
        $this->device = $this->deviceFor($this->storekeeper);

        $this->tomato = $this->product('طماطم', '5.00', '3.00');
        $this->banana = $this->product('موز', '8.00', '5.00');
        $this->stockIn($this->tomato, '50', '3.00');
        $this->stockIn($this->banana, '20', '5.00');
    }

    #[Test]
    public function wastage_leaves_stock_at_the_average_cost_and_is_recorded(): void
    {
        // UC-07: موز 1.2 كغم نضج زائد
        $record = app(WastageService::class)->record($this->storekeeper, $this->device, $this->banana, '1.2', WastageReason::Overripe, 'بقع سوداء');

        $this->assertSame('6.00', $record->total_cost);
        $this->assertSame('18.800', $this->qty($this->banana));
        $this->assertSame(WastageReason::Overripe, $record->reason);
        $this->assertSame('-1.200', StockMovement::find($record->stock_movement_id)->quantity);

        $cashier = $this->userWithRole(Roles::CASHIER);
        $this->assertThrows(fn () => app(WastageService::class)->record($cashier, $this->device, $this->banana, '1', WastageReason::Spoiled), AuthorizationException::class);
    }

    #[Test]
    public function wasting_a_whole_batch_marks_it_expired(): void
    {
        $batch = StockBatch::create([
            'branch_id' => 1, 'product_id' => $this->banana->id, 'received_at' => now(),
            'expiry_date' => now()->addDay()->toDateString(), 'initial_qty' => '5', 'remaining_qty' => '5', 'unit_cost' => '5', 'status' => 'active',
        ]);

        app(WastageService::class)->record($this->storekeeper, $this->device, $this->banana, '5', WastageReason::Expired, batchId: $batch->id);

        $this->assertSame('expired', $batch->fresh()->status);
        $this->assertSame('0.000', $batch->fresh()->remaining_qty);
    }

    #[Test]
    public function a_damaged_return_appears_in_the_wastage_log(): void
    {
        $sale = app(SaleService::class)->create($this->manager, $this->device, new SaleInput(items: [new SaleItemInput($this->unitOf($this->tomato)->id, '4')], payments: [new \App\Services\Sales\SalePaymentInput($this->cashMethod()->id, '20')]));

        app(SaleReturnService::class)->create($this->manager, $this->device, $sale, [['sale_item_id' => $sale->items->sole()->id, 'quantity' => '1', 'condition' => 'damaged']], 'معطوب');

        $record = WastageRecord::sole();
        $this->assertSame(WastageReason::ReturnedDamaged, $record->reason);
        $this->assertSame('3.00', $record->total_cost);
        $this->assertNotNull($record->sale_return_id);
    }

    #[Test]
    public function a_manual_adjustment_moves_only_the_difference(): void
    {
        $service = app(StockAdjustmentService::class);

        $down = $service->setQuantity($this->storekeeper, $this->device, $this->tomato, '45', 'كسر صندوق');
        $this->assertSame('-5.000', $down->quantity);

        $up = $service->setQuantity($this->storekeeper, $this->device, $this->tomato, '47.5', 'خطأ عدّ سابق');
        $this->assertSame('2.500', $up->quantity);
        $this->assertSame('3.0000', $up->unit_cost, 'الزيادة بالتكلفة الحالية فلا يتغير المتوسط');

        $this->assertNull($service->setQuantity($this->storekeeper, $this->device, $this->tomato, '47.5', 'لا شيء'));
    }

    #[Test]
    public function a_stock_count_settles_against_the_balance_at_approval(): void
    {
        $counts = app(StockCountService::class);
        $count = $counts->start($this->storekeeper, $this->device);
        $this->assertCount(2, $count->items);
        $this->assertMatchesRegularExpression('/^SC-A\d{2}-2611-\d{6}$/', $count->count_no);

        $counts->record($this->storekeeper, $count, [$this->tomato->id => '47', $this->banana->id => null]);

        // بيع أثناء العد: 2 كغم طماطم (الرصيد الآن 48)
        app(SaleService::class)->create($this->manager, $this->device, new SaleInput(items: [new SaleItemInput($this->unitOf($this->tomato)->id, '2')], payments: [new \App\Services\Sales\SalePaymentInput($this->cashMethod()->id, '10')]));

        $this->assertThrows(fn () => $counts->approve($this->storekeeper, $this->device, $count), AuthorizationException::class);

        $approved = $counts->approve($this->manager, $this->device, $count);

        $this->assertSame('approved', $approved->status);
        $this->assertSame('47.000', $this->qty($this->tomato));
        $this->assertSame('20.000', $this->qty($this->banana), 'المنتج غير المعدود لا يُسوّى');
        $this->assertSame('-3.00', $approved->difference_value);
        $this->assertSame(1, StockMovement::where('movement_type', 'count_adjustment')->count());
    }

    #[Test]
    public function the_low_stock_alert_fires_once_when_crossing_the_minimum(): void
    {
        $this->banana->update(['min_stock_qty' => '15']);

        $this->sell($this->banana, '4'); // 16: فوق الحد
        $this->assertSame(0, $this->manager->notifications()->count());

        $this->sell($this->banana, '2'); // 14: عبر الحد
        $this->sell($this->banana, '1'); // 13: ما زال تحته، لا إشعار جديد

        $this->assertSame(1, $this->manager->notifications()->count());
        $this->assertSame(1, $this->storekeeper->notifications()->count());
        $this->assertSame('low_stock', $this->manager->notifications()->first()->data['kind']);
    }

    #[Test]
    public function the_stock_api_lists_levels_statuses_and_expiring_batches(): void
    {
        $this->banana->update(['min_stock_qty' => '25']);
        StockBatch::create([
            'branch_id' => 1, 'product_id' => $this->banana->id, 'received_at' => now(),
            'expiry_date' => now()->addDays(2)->toDateString(), 'initial_qty' => '20', 'remaining_qty' => '20', 'unit_cost' => '5', 'status' => 'active',
        ]);

        $this->actingAsRole(Roles::CASHIER);
        $this->getJson('/api/v1/stock')->assertForbidden();

        $this->actingAsDevice($this->storekeeper);
        $this->getJson('/api/v1/stock')->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total_stock_value', '250.00');
        $this->getJson('/api/v1/stock?status=low')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name_ar', 'موز')
            ->assertJsonPath('data.0.status', 'low');
        $this->getJson('/api/v1/stock/expiring?days=3')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.days_left', 2)
            ->assertJsonPath('data.0.value', '100.00');

        $this->postJson('/api/v1/stock/wastage', ['product_id' => $this->tomato->id, 'quantity' => '2', 'reason' => 'spoiled'])
            ->assertCreated()->assertJsonPath('data.reason_ar', 'تالف')->assertJsonPath('data.total_cost', '6.00');
        $this->postJson('/api/v1/stock/wastage', ['product_id' => $this->tomato->id, 'quantity' => '1', 'reason' => 'returned_damaged'])
            ->assertUnprocessable();

        $this->getJson("/api/v1/stock/{$this->tomato->id}/movements")->assertOk()->assertJsonPath('data.0.movement_type', 'wastage');
    }

    #[Test]
    public function the_count_api_runs_the_full_flow(): void
    {
        $this->actingAsDevice($this->storekeeper);
        $id = $this->postJson('/api/v1/stock-counts', ['scope' => 'selected', 'product_ids' => [$this->tomato->id]])
            ->assertCreated()->assertJsonCount(1, 'data.items')->json('data.id');

        $this->patchJson("/api/v1/stock-counts/{$id}/items", ['items' => [['product_id' => $this->tomato->id, 'counted_qty' => '52']]])
            ->assertOk()->assertJsonPath('data.items.0.counted_qty', '52.000');
        $this->postJson("/api/v1/stock-counts/{$id}/approve")->assertForbidden();

        $this->actingAsDevice($this->manager);
        $this->postJson("/api/v1/stock-counts/{$id}/approve")->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.difference_value', '6.00');
        $this->postJson("/api/v1/stock-counts/{$id}/cancel")->assertUnprocessable();
    }

    private function sell(Product $product, string $kg): void
    {
        app(SaleService::class)->create($this->manager, $this->device, new SaleInput(
            items: [new SaleItemInput($this->unitOf($product)->id, $kg)],
            payments: [new \App\Services\Sales\SalePaymentInput($this->cashMethod()->id, (string) (intval($kg) * 8))],
        ));
    }

    private function qty(Product $product): string
    {
        return StockLevel::where('product_id', $product->id)->value('quantity');
    }
}
