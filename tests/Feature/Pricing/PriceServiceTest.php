<?php

namespace Tests\Feature\Pricing;

use App\Enums\PriceChangeMethod;
use App\Enums\PriceType;
use App\Exceptions\NoPriceChangesException;
use App\Models\Category;
use App\Models\PriceChangeBatch;
use App\Models\PriceHistory;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Unit;
use App\Models\User;
use App\Services\Pricing\PriceChangeItem;
use App\Services\Pricing\PriceService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PriceServiceTest extends TestCase
{
    use RefreshDatabase;

    private PriceService $service;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([BranchSeeder::class, UnitSeeder::class, CategorySeeder::class, RolesAndPermissionsSeeder::class]);

        $this->service = app(PriceService::class);
        $this->admin = User::factory()->create();
        $this->admin->assignRole(RolesAndPermissionsSeeder::ADMIN);
    }

    #[Test]
    public function first_price_opens_a_history_row_with_no_old_price(): void
    {
        $kg = $this->tomatoKg();

        $batch = $this->service->apply($this->admin, [new PriceChangeItem($kg->id, PriceType::Sale, '5.00')]);

        $row = PriceHistory::sole();
        $this->assertNull($row->old_price);
        $this->assertSame('5.00', $row->new_price);
        $this->assertNull($row->effective_to);
        $this->assertSame($batch->id, $row->batch_id);
        $this->assertSame(1, $batch->items_count);
        $this->assertSame('5.00', $kg->fresh()->sale_price);
    }

    #[Test]
    public function changing_a_price_closes_the_old_row_and_keeps_it(): void
    {
        $kg = $this->tomatoKg();
        $this->service->apply($this->admin, [new PriceChangeItem($kg->id, PriceType::Sale, '5.00')]);

        $this->travel(1)->days();
        $this->service->apply($this->admin, [new PriceChangeItem($kg->id, PriceType::Sale, '7.00')]);

        $rows = PriceHistory::orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertNotNull($rows[0]->effective_to, 'السعر القديم يجب أن يُغلق');
        $this->assertSame('5.00', $rows[0]->new_price, 'السعر القديم لا يُعدَّل');
        $this->assertSame('5.00', $rows[1]->old_price);
        $this->assertSame('7.00', $rows[1]->new_price);
        $this->assertEquals($rows[0]->effective_to, $rows[1]->effective_from);
        $this->assertSame(1, PriceHistory::open()->count());
        $this->assertSame('7.00', $kg->fresh()->sale_price);
    }

    #[Test]
    public function price_at_returns_the_price_that_was_valid_at_that_moment(): void
    {
        // مثال المتطلبات: الطماطم اليوم 5 وغداً 7
        $kg = $this->tomatoKg();

        $this->travelTo('2026-11-29 09:00:00');
        $this->service->apply($this->admin, [new PriceChangeItem($kg->id, PriceType::Sale, '5.00')]);

        $this->travelTo('2026-11-30 09:00:00');
        $this->service->apply($this->admin, [new PriceChangeItem($kg->id, PriceType::Sale, '7.00')]);

        $this->assertSame('5.00', $this->service->priceAt($kg, PriceType::Sale, now()->parse('2026-11-29 18:00:00')));
        $this->assertSame('7.00', $this->service->priceAt($kg, PriceType::Sale, now()->parse('2026-11-30 10:00:00')));
        $this->assertNull($this->service->priceAt($kg, PriceType::Sale, now()->parse('2026-11-28 10:00:00')));
        $this->assertSame('7.00', $this->service->currentPrice($kg, PriceType::Sale));
    }

    #[Test]
    public function sale_and_purchase_prices_are_tracked_separately(): void
    {
        $kg = $this->tomatoKg();

        $this->service->apply($this->admin, [
            new PriceChangeItem($kg->id, PriceType::Sale, '5.00'),
            new PriceChangeItem($kg->id, PriceType::Purchase, '3.00'),
        ]);

        $kg->refresh();
        $this->assertSame('5.00', $kg->sale_price);
        $this->assertSame('3.00', $kg->purchase_price);
        $this->assertSame(2, PriceHistory::open()->count());
    }

    #[Test]
    public function a_bulk_update_is_one_batch_and_skips_unchanged_prices(): void
    {
        $tomato = $this->tomatoKg();
        $cucumber = $this->productUnit('خيار', 'CUC-1');
        $this->service->apply($this->admin, [
            new PriceChangeItem($tomato->id, PriceType::Sale, '5.00'),
            new PriceChangeItem($cucumber->id, PriceType::Sale, '4.00'),
        ]);

        $batch = $this->service->apply($this->admin, [
            new PriceChangeItem($tomato->id, PriceType::Sale, '5.50'),
            new PriceChangeItem($cucumber->id, PriceType::Sale, '4.00'), // لم يتغير
        ], PriceChangeMethod::BulkPercent, 'زيادة السوق', methodValue: '10');

        $this->assertSame(1, $batch->items_count);
        $this->assertSame(PriceChangeMethod::BulkPercent, $batch->method);
        $this->assertSame(3, PriceHistory::count());
        $this->assertSame(2, PriceChangeBatch::count());
    }

    #[Test]
    public function nothing_is_saved_when_no_price_changed(): void
    {
        $kg = $this->tomatoKg();
        $this->service->apply($this->admin, [new PriceChangeItem($kg->id, PriceType::Sale, '5.00')]);

        try {
            $this->service->apply($this->admin, [new PriceChangeItem($kg->id, PriceType::Sale, '5.0')]);
            $this->fail('كان يجب رفع NoPriceChangesException');
        } catch (NoPriceChangesException) {
            // متوقع
        }

        $this->assertSame(1, PriceChangeBatch::count(), 'الدفعة الفارغة يجب أن تُلغى');
        $this->assertSame(1, PriceHistory::count());
    }

    #[Test]
    public function a_cashier_cannot_change_prices(): void
    {
        $cashier = User::factory()->create();
        $cashier->assignRole(RolesAndPermissionsSeeder::CASHIER);

        $this->expectException(AuthorizationException::class);

        $this->service->apply($cashier, [new PriceChangeItem($this->tomatoKg()->id, PriceType::Sale, '5.00')]);
    }

    #[Test]
    public function invalid_prices_are_rejected_before_touching_the_database(): void
    {
        $kg = $this->tomatoKg();

        foreach (['-1', 'abc', '5.005'] as $bad) {
            try {
                $this->service->apply($this->admin, [new PriceChangeItem($kg->id, PriceType::Sale, $bad)]);
                $this->fail("السعر {$bad} كان يجب أن يُرفض");
            } catch (InvalidArgumentException) {
                // متوقع
            }
        }

        $this->assertSame(0, PriceChangeBatch::count());
    }

    #[Test]
    public function duplicate_lines_in_one_request_are_rejected(): void
    {
        $kg = $this->tomatoKg();

        $this->expectException(InvalidArgumentException::class);

        $this->service->apply($this->admin, [
            new PriceChangeItem($kg->id, PriceType::Sale, '5.00'),
            new PriceChangeItem($kg->id, PriceType::Sale, '6.00'),
        ]);
    }

    #[Test]
    public function the_database_refuses_two_open_prices_for_the_same_unit(): void
    {
        // يثبت أن القيد على مستوى قاعدة البيانات يعمل حتى لو تجاوز أحدٌ الـ Service
        $kg = $this->tomatoKg();
        $this->service->apply($this->admin, [new PriceChangeItem($kg->id, PriceType::Sale, '5.00')]);

        $this->expectException(QueryException::class);

        PriceHistory::create([
            'product_unit_id' => $kg->id,
            'price_type' => PriceType::Sale,
            'new_price' => '9.00',
            'effective_from' => now(),
            'changed_by' => $this->admin->id,
        ]);
    }

    #[Test]
    public function the_database_refuses_a_negative_price(): void
    {
        $this->expectException(QueryException::class);

        PriceHistory::create([
            'product_unit_id' => $this->tomatoKg()->id,
            'price_type' => PriceType::Sale,
            'new_price' => '-1.00',
            'effective_from' => now(),
            'changed_by' => $this->admin->id,
        ]);
    }

    private function tomatoKg(): ProductUnit
    {
        return $this->productUnit('طماطم', 'TOM-1');
    }

    private function productUnit(string $name, string $sku): ProductUnit
    {
        $kg = Unit::where('code', Unit::KG)->firstOrFail();

        $product = Product::create([
            'branch_id' => 1,
            'category_id' => Category::where('name_ar', 'خضروات')->value('id'),
            'name_ar' => $name,
            'sku' => $sku,
            'base_unit_id' => $kg->id,
        ]);

        return ProductUnit::create([
            'product_id' => $product->id,
            'unit_id' => $kg->id,
            'conversion_factor' => '1',
            'is_default_sale' => true,
        ]);
    }
}
