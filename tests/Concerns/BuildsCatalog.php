<?php

namespace Tests\Concerns;

use App\Enums\StockMovementType;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Device;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Unit;
use App\Models\User;
use App\Services\Auth\DeviceRegistrar;
use App\Services\Catalog\ProductService;
use App\Services\Inventory\StockService;
use Database\Seeders\RolesAndPermissionsSeeder as Roles;
use Illuminate\Support\Str;

/** مساعدات لبناء منتجات بمخزون وأسعار، وعملاء، وأجهزة داخل الاختبارات. */
trait BuildsCatalog
{
    protected function admin(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole(Roles::ADMIN);

        return $admin;
    }

    protected function deviceFor(User $user): Device
    {
        return app(DeviceRegistrar::class)->register($user, ['uuid' => (string) Str::uuid(), 'name' => 'POS']);
    }

    /** منتج بالكيلو، ومعه صندوق (10 كغم) اختيارياً. */
    protected function product(string $name, string $salePrice, string $purchasePrice = '0', ?string $boxPrice = null, string $baseUnit = Unit::KG): Product
    {
        $baseId = Unit::where('code', $baseUnit)->value('id');
        $units = [['unit_id' => $baseId, 'conversion_factor' => '1', 'sale_price' => $salePrice, 'purchase_price' => $purchasePrice]];

        if ($boxPrice !== null) {
            $units[] = ['unit_id' => Unit::where('code', Unit::BOX)->value('id'), 'conversion_factor' => '10', 'sale_price' => $boxPrice];
        }

        return app(ProductService::class)->create(User::role(Roles::ADMIN)->first() ?? $this->admin(), [
            'name_ar' => $name,
            'category_id' => Category::where('name_ar', 'خضروات')->value('id'),
            'base_unit_id' => $baseId,
            'units' => $units,
        ]);
    }

    protected function unitOf(Product $product, string $code = Unit::KG): ProductUnit
    {
        return $product->units()->whereHas('unit', fn ($q) => $q->where('code', $code))->sole();
    }

    protected function stockIn(Product $product, string $qty, string $cost): void
    {
        app(StockService::class)->post($product, StockMovementType::Opening, $qty, User::role(Roles::ADMIN)->first(), unitCost: $cost);
    }

    protected function customer(string $name = 'أبو محمد', ?string $limit = null): Customer
    {
        return Customer::create(['branch_id' => 1, 'name' => $name, 'phone' => '059'.random_int(1000000, 9999999), 'credit_limit' => $limit]);
    }

    protected function cashMethod(): PaymentMethod
    {
        return PaymentMethod::where('code', PaymentMethod::CASH)->sole();
    }
}
