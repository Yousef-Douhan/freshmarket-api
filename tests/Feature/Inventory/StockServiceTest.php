<?php

namespace Tests\Feature\Inventory;

use App\Enums\StockMovementType;
use App\Exceptions\BusinessRuleException;
use App\Models\StockLevel;
use App\Models\StockMovement;
use App\Services\Inventory\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AuthenticatesApi;
use Tests\Concerns\BuildsCatalog;
use Tests\TestCase;

class StockServiceTest extends TestCase
{
    use AuthenticatesApi, BuildsCatalog, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBasics();
        $this->admin();
    }

    #[Test]
    public function weighted_average_cost_follows_the_analysis_document_example(): void
    {
        // القسم 8.2: 20 كغم بـ 2.50 ثم 50 كغم بـ 3.00 = 2.8571
        $tomato = $this->product('طماطم', '5.00');
        $this->stockIn($tomato, '20', '2.50');
        $this->stockIn($tomato, '50', '3.00');

        $level = StockLevel::where('product_id', $tomato->id)->sole();
        $this->assertSame('70.000', $level->quantity);
        $this->assertSame('2.8571', $level->avg_cost);
        $this->assertSame('200.00', $level->stock_value);
    }

    #[Test]
    public function outgoing_movements_use_the_current_average_and_do_not_change_it(): void
    {
        $tomato = $this->product('طماطم', '5.00');
        $this->stockIn($tomato, '20', '2.50');
        $this->stockIn($tomato, '50', '3.00');

        $out = app(StockService::class)->post($tomato, StockMovementType::Wastage, '-1.2', \App\Models\User::first());

        $this->assertSame('-1.200', $out->quantity);
        $this->assertSame('2.8571', $out->unit_cost);
        $this->assertSame('-3.43', $out->total_cost);
        $this->assertSame('68.800', $out->qty_after);
        $this->assertSame('2.8571', StockLevel::where('product_id', $tomato->id)->value('avg_cost'));
    }

    #[Test]
    public function selling_before_any_purchase_uses_the_purchase_price_and_goes_negative(): void
    {
        $tomato = $this->product('طماطم', '5.00', '3.20');

        $out = app(StockService::class)->post($tomato, StockMovementType::Sale, '-2', \App\Models\User::first());

        $this->assertSame('3.2000', $out->unit_cost);
        $this->assertSame('-2.000', StockLevel::where('product_id', $tomato->id)->value('quantity'));
    }

    #[Test]
    public function a_new_purchase_after_negative_stock_resets_the_average_to_its_cost(): void
    {
        $tomato = $this->product('طماطم', '5.00', '3.20');
        app(StockService::class)->post($tomato, StockMovementType::Sale, '-2', \App\Models\User::first());

        $this->stockIn($tomato, '10', '2.80');

        $level = StockLevel::where('product_id', $tomato->id)->sole();
        $this->assertSame('8.000', $level->quantity);
        $this->assertSame('2.8000', $level->avg_cost);
    }

    #[Test]
    public function incoming_stock_requires_a_cost_and_zero_quantity_is_rejected(): void
    {
        $tomato = $this->product('طماطم', '5.00');
        $service = app(StockService::class);

        $this->assertThrows(fn () => $service->post($tomato, StockMovementType::Purchase, '5', \App\Models\User::first()), BusinessRuleException::class);
        $this->assertThrows(fn () => $service->post($tomato, StockMovementType::Purchase, '0', \App\Models\User::first(), unitCost: '1'), BusinessRuleException::class);
        $this->assertSame(0, StockMovement::count());
    }

    #[Test]
    public function the_level_can_be_rebuilt_from_the_movements(): void
    {
        $tomato = $this->product('طماطم', '5.00');
        $this->stockIn($tomato, '20', '2.50');
        app(StockService::class)->post($tomato, StockMovementType::Sale, '-3.750', \App\Models\User::first());

        $this->assertSame(
            (string) StockMovement::where('product_id', $tomato->id)->sum('quantity'),
            StockLevel::where('product_id', $tomato->id)->value('quantity'),
        );
    }
}
