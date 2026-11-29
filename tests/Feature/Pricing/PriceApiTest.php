<?php

namespace Tests\Feature\Pricing;

use App\Models\Category;
use App\Models\ProductUnit;
use App\Models\Unit;
use Database\Seeders\RolesAndPermissionsSeeder as Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AuthenticatesApi;
use Tests\TestCase;

class PriceApiTest extends TestCase
{
    use AuthenticatesApi, RefreshDatabase;

    private int $kgUnitId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBasics();

        $this->actingAsRole(Roles::ADMIN);
        $product = $this->postJson('/api/v1/products', [
            'name_ar' => 'طماطم',
            'category_id' => Category::where('name_ar', 'خضروات')->value('id'),
            'base_unit_id' => Unit::where('code', Unit::KG)->value('id'),
            'units' => [[
                'unit_id' => Unit::where('code', Unit::KG)->value('id'),
                'conversion_factor' => '1',
                'sale_price' => '5.00',
                'purchase_price' => '3.00',
            ]],
        ])->assertCreated();

        $this->kgUnitId = $product->json('data.units.0.id');
    }

    #[Test]
    public function an_admin_changes_a_price_through_the_api(): void
    {
        $this->postJson('/api/v1/prices', [
            'reason' => 'ارتفاع سعر السوق',
            'items' => [['product_unit_id' => $this->kgUnitId, 'type' => 'sale', 'price' => '7.00']],
        ])->assertCreated()
            ->assertJsonPath('data.items_count', 1)
            ->assertJsonPath('data.items.0.old_price', '5.00')
            ->assertJsonPath('data.items.0.new_price', '7.00');

        $this->assertSame('7.00', ProductUnit::find($this->kgUnitId)->sale_price);
    }

    #[Test]
    public function a_cashier_cannot_change_prices_or_see_history(): void
    {
        $this->actingAsRole(Roles::CASHIER);

        $this->postJson('/api/v1/prices', [
            'items' => [['product_unit_id' => $this->kgUnitId, 'type' => 'sale', 'price' => '1.00']],
        ])->assertForbidden();

        $this->getJson("/api/v1/product-units/{$this->kgUnitId}/price-history")->assertForbidden();
    }

    #[Test]
    public function sending_the_same_price_returns_a_clear_error_code(): void
    {
        $this->postJson('/api/v1/prices', [
            'items' => [['product_unit_id' => $this->kgUnitId, 'type' => 'sale', 'price' => '5.00']],
        ])->assertUnprocessable()->assertJsonPath('code', 'no_price_changes');
    }

    #[Test]
    public function prices_must_be_decimal_strings_with_two_places_at_most(): void
    {
        $this->postJson('/api/v1/prices', [
            'items' => [['product_unit_id' => $this->kgUnitId, 'type' => 'sale', 'price' => '7.555']],
        ])->assertUnprocessable()->assertJsonValidationErrors('items.0.price');
    }

    #[Test]
    public function duplicate_lines_return_a_business_rule_error(): void
    {
        $this->postJson('/api/v1/prices', [
            'items' => [
                ['product_unit_id' => $this->kgUnitId, 'type' => 'sale', 'price' => '6.00'],
                ['product_unit_id' => $this->kgUnitId, 'type' => 'sale', 'price' => '7.00'],
            ],
        ])->assertUnprocessable()->assertJsonPath('code', 'business_rule');
    }

    #[Test]
    public function history_lists_newest_first_with_who_changed_it(): void
    {
        $this->postJson('/api/v1/prices', [
            'items' => [['product_unit_id' => $this->kgUnitId, 'type' => 'sale', 'price' => '7.00']],
        ])->assertCreated();

        $this->getJson("/api/v1/product-units/{$this->kgUnitId}/price-history?type=sale")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.new_price', '7.00')
            ->assertJsonPath('data.0.is_current', true)
            ->assertJsonPath('data.1.new_price', '5.00')
            ->assertJsonPath('data.1.is_current', false);

        $this->assertNotNull($this->getJson("/api/v1/product-units/{$this->kgUnitId}/price-history")->json('data.0.changed_by.name'));
    }

    #[Test]
    public function preview_calculates_without_saving(): void
    {
        $this->postJson('/api/v1/prices/preview', [
            'type' => 'sale',
            'method' => 'percent',
            'value' => '10',
            'round_step' => '0.10',
        ])->assertOk()
            ->assertJsonPath('data.0.current_price', '5.00')
            ->assertJsonPath('data.0.proposed_price', '5.50')
            ->assertJsonPath('data.0.changed', true);

        $this->postJson('/api/v1/prices/preview', [
            'type' => 'sale',
            'method' => 'cost_margin',
            'value' => '50',
        ])->assertOk()
            ->assertJsonPath('data.0.proposed_price', '4.50')
            ->assertJsonPath('data.0.margin_percent', '50.00');

        $this->assertSame('5.00', ProductUnit::find($this->kgUnitId)->sale_price, 'المعاينة لا تحفظ شيئاً');
    }
}
