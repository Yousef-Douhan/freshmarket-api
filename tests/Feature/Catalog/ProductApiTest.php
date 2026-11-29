<?php

namespace Tests\Feature\Catalog;

use App\Enums\PriceType;
use App\Models\Category;
use App\Models\PriceHistory;
use App\Models\Product;
use App\Models\Unit;
use Database\Seeders\RolesAndPermissionsSeeder as Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AuthenticatesApi;
use Tests\TestCase;

class ProductApiTest extends TestCase
{
    use AuthenticatesApi, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBasics();
    }

    #[Test]
    public function an_inventory_manager_creates_a_product_with_units_and_initial_prices(): void
    {
        $this->actingAsRole(Roles::INVENTORY_MANAGER);

        $response = $this->postJson('/api/v1/products', $this->tomatoPayload());

        $response->assertCreated()
            ->assertJsonPath('data.name_ar', 'طماطم')
            ->assertJsonPath('data.base_unit_code', 'KG')
            ->assertJsonCount(2, 'data.units');

        $kg = collect($response->json('data.units'))->firstWhere('unit_code', 'KG');
        $box = collect($response->json('data.units'))->firstWhere('unit_code', 'BOX');

        $this->assertSame('5.00', $kg['sale_price']);
        $this->assertSame('3.00', $kg['purchase_price']);
        $this->assertTrue($kg['is_default_sale']);
        $this->assertSame('45.00', $box['sale_price']);
        $this->assertSame('10.000000', $box['conversion_factor']);
        $this->assertNotEmpty($response->json('data.sku'), 'الكود يُولَّد تلقائياً إن لم يُرسل');

        // الأسعار الأولية مسجلة في السجل التاريخي، لا في product_units فقط
        $this->assertSame(4, PriceHistory::count());
        $this->assertSame(1, PriceHistory::where('price_type', PriceType::Sale)->where('new_price', '45.00')->count());
    }

    #[Test]
    public function a_cashier_cannot_create_products(): void
    {
        $this->actingAsRole(Roles::CASHIER);

        $this->postJson('/api/v1/products', $this->tomatoPayload())->assertForbidden();
        $this->assertSame(0, Product::count());
    }

    #[Test]
    public function the_base_unit_must_be_included_with_factor_one(): void
    {
        $this->actingAsRole(Roles::ADMIN);

        $payload = $this->tomatoPayload();
        $payload['units'][0]['conversion_factor'] = '2';

        $this->postJson('/api/v1/products', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('units');

        $payload['units'] = [$this->tomatoPayload()['units'][1]]; // الصندوق فقط
        $this->postJson('/api/v1/products', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('units');
    }

    #[Test]
    public function product_names_are_unique_per_branch(): void
    {
        $this->actingAsRole(Roles::ADMIN);

        $this->postJson('/api/v1/products', $this->tomatoPayload())->assertCreated();
        $this->postJson('/api/v1/products', $this->tomatoPayload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name_ar');
    }

    #[Test]
    public function a_cashier_can_list_and_search_products(): void
    {
        $this->actingAsRole(Roles::ADMIN);
        $this->postJson('/api/v1/products', $this->tomatoPayload())->assertCreated();
        $this->postJson('/api/v1/products', $this->payload('خيار', 'Cucumber'))->assertCreated();

        $this->actingAsRole(Roles::CASHIER);

        $this->getJson('/api/v1/products')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/products?search=طما')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name_ar', 'طماطم');
        $this->getJson('/api/v1/products?barcode=6251234567890')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    #[Test]
    public function updating_a_product_does_not_touch_existing_prices(): void
    {
        $this->actingAsRole(Roles::ADMIN);
        $id = $this->postJson('/api/v1/products', $this->tomatoPayload())->json('data.id');
        $kgUnitId = Unit::where('code', Unit::KG)->value('id');

        $this->patchJson("/api/v1/products/{$id}", [
            'name_en' => 'Fresh tomato',
            'units' => [['unit_id' => $kgUnitId, 'conversion_factor' => '1', 'sale_price' => '99.00']],
        ])->assertOk()
            ->assertJsonPath('data.name_en', 'Fresh tomato')
            ->assertJsonPath('data.version', 2);

        $kg = Product::find($id)->units()->where('unit_id', $kgUnitId)->sole();
        $this->assertSame('5.00', $kg->sale_price, 'تغيير السعر لا يكون من تعديل المنتج');
    }

    #[Test]
    public function a_new_unit_added_on_update_gets_its_initial_price(): void
    {
        $this->actingAsRole(Roles::ADMIN);
        $id = $this->postJson('/api/v1/products', $this->tomatoPayload())->json('data.id');
        $gramId = Unit::where('code', Unit::G)->value('id');

        $this->patchJson("/api/v1/products/{$id}", [
            'units' => [['unit_id' => $gramId, 'conversion_factor' => '0.001', 'sale_price' => '0.01']],
        ])->assertOk()->assertJsonCount(3, 'data.units');

        $this->assertSame('0.01', Product::find($id)->units()->where('unit_id', $gramId)->value('sale_price'));
    }

    #[Test]
    public function the_base_unit_cannot_be_deactivated(): void
    {
        $this->actingAsRole(Roles::ADMIN);
        $id = $this->postJson('/api/v1/products', $this->tomatoPayload())->json('data.id');

        $this->patchJson("/api/v1/products/{$id}", [
            'units' => [['unit_id' => Unit::where('code', Unit::KG)->value('id'), 'conversion_factor' => '1', 'is_active' => false]],
        ])->assertUnprocessable()->assertJsonValidationErrors('units');
    }

    #[Test]
    public function categories_and_units_are_listed(): void
    {
        $this->actingAsRole(Roles::CASHIER);

        $this->getJson('/api/v1/categories')->assertOk()->assertJsonCount(4, 'data')
            ->assertJsonPath('data.0.kind', 'vegetables');
        $this->getJson('/api/v1/units')->assertOk()->assertJsonCount(5, 'data');
    }

    private function tomatoPayload(): array
    {
        return $this->payload('طماطم', 'Tomato', '6251234567890');
    }

    private function payload(string $ar, string $en, ?string $boxBarcode = null): array
    {
        return [
            'name_ar' => $ar,
            'name_en' => $en,
            'category_id' => Category::where('name_ar', 'خضروات')->value('id'),
            'base_unit_id' => Unit::where('code', Unit::KG)->value('id'),
            'min_stock_qty' => '10',
            'units' => [
                [
                    'unit_id' => Unit::where('code', Unit::KG)->value('id'),
                    'conversion_factor' => '1',
                    'sale_price' => '5.00',
                    'purchase_price' => '3.00',
                ],
                [
                    'unit_id' => Unit::where('code', Unit::BOX)->value('id'),
                    'conversion_factor' => '10',
                    'barcode' => $boxBarcode,
                    'sale_price' => '45.00',
                    'purchase_price' => '30.00',
                ],
            ],
        ];
    }
}
