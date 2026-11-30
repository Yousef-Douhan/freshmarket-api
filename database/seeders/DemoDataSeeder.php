<?php

namespace Database\Seeders;

use App\Enums\StockMovementType;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use App\Services\Catalog\ProductService;
use App\Services\Customers\CustomerService;
use App\Services\Inventory\StockService;
use App\Support\Money;
use Database\Seeders\RolesAndPermissionsSeeder as Roles;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * بيانات تجريبية للتطوير فقط (ليست ضمن DatabaseSeeder):
 *   php artisan db:seed --class=DemoDataSeeder
 *
 * أصناف خضار وفواكه وورقيات بأسعار بيع وشراء ومخزون افتتاحي، وثلاثة عملاء.
 * تمر عبر نفس الخدمات (سجل الأسعار، حركات المخزون بمتوسط التكلفة)، وتشغيلها مرة ثانية لا يكرر شيئاً.
 */
class DemoDataSeeder extends Seeder
{
    /** [الاسم، الفئة، الوحدة الأساسية، سعر البيع، سعر الشراء، المخزون الافتتاحي، الحد الأدنى، سعر صندوق 10 كغم أو null] */
    private const PRODUCTS = [
        ['طماطم', 'خضروات', Unit::KG, '5.00', '3.50', '80', '10', '45.00'],
        ['خيار', 'خضروات', Unit::KG, '4.00', '2.50', '60', '10', '35.00'],
        ['بطاطا', 'خضروات', Unit::KG, '3.50', '2.20', '120', '20', '30.00'],
        ['بصل', 'خضروات', Unit::KG, '3.00', '2.00', '90', '15', '26.00'],
        ['كوسا', 'خضروات', Unit::KG, '6.00', '4.00', '30', '8', null],
        ['باذنجان', 'خضروات', Unit::KG, '5.00', '3.00', '35', '8', null],
        ['فلفل حلو', 'خضروات', Unit::KG, '8.00', '5.50', '20', '5', null],
        ['جزر', 'خضروات', Unit::KG, '4.50', '3.00', '40', '8', null],
        ['ليمون', 'خضروات', Unit::KG, '7.00', '5.00', '25', '5', null],
        ['ثوم', 'خضروات', Unit::KG, '15.00', '11.00', '8', '3', null],
        ['موز', 'فواكه', Unit::KG, '7.00', '5.00', '50', '10', '65.00'],
        ['تفاح', 'فواكه', Unit::KG, '9.00', '6.50', '45', '10', '85.00'],
        ['برتقال', 'فواكه', Unit::KG, '5.00', '3.50', '70', '15', '45.00'],
        ['عنب', 'فواكه', Unit::KG, '12.00', '8.50', '18', '5', null],
        ['فراولة', 'فواكه', Unit::KG, '18.00', '13.00', '10', '4', null],
        ['بطيخ', 'فواكه', Unit::KG, '2.50', '1.60', '150', '30', null],
        ['مانجا', 'فواكه', Unit::KG, '15.00', '11.00', '15', '4', null],
        ['نعناع', 'ورقيات', Unit::BUNDLE, '2.00', '1.20', '30', '10', null],
        ['بقدونس', 'ورقيات', Unit::BUNDLE, '2.00', '1.20', '25', '10', null],
        ['خس', 'ورقيات', Unit::PIECE, '3.00', '2.00', '20', '6', null],
    ];

    /** [الاسم، الهاتف، سقف الدين] */
    private const CUSTOMERS = [
        ['أبو محمد', '0599111222', '500'],
        ['أم أحمد', '0599333444', '300'],
        ['مطعم الريف', '0599555666', '2000'],
    ];

    public function run(): void
    {
        $admin = User::role(Roles::ADMIN)->first()
            ?? throw new RuntimeException('لا يوجد مستخدم مدير. شغّل AdminUserSeeder أولاً.');

        $units = Unit::query()->pluck('id', 'code');
        $categories = Category::query()->where('branch_id', $admin->branch_id)->pluck('id', 'name_ar');

        $created = 0;
        foreach (self::PRODUCTS as [$name, $category, $baseUnit, $sale, $purchase, $stock, $min, $boxPrice]) {
            if (Product::query()->where('branch_id', $admin->branch_id)->where('name_ar', $name)->exists()) {
                continue;
            }

            $productUnits = [[
                'unit_id' => $units[$baseUnit],
                'conversion_factor' => '1',
                'sale_price' => $sale,
                'purchase_price' => $purchase,
                'is_default_sale' => true,
                'is_default_purchase' => $boxPrice === null,
            ]];
            if ($boxPrice !== null) {
                $productUnits[] = [
                    'unit_id' => $units[Unit::BOX],
                    'conversion_factor' => '10',
                    'sale_price' => $boxPrice,
                    'purchase_price' => Money::str(Money::of($purchase)->multipliedBy(10)),
                    'is_default_purchase' => true,
                ];
            }

            $product = app(ProductService::class)->create($admin, [
                'name_ar' => $name,
                'category_id' => $categories[$category],
                'base_unit_id' => $units[$baseUnit],
                'min_stock_qty' => $min,
                'units' => $productUnits,
            ]);

            app(StockService::class)->post($product, StockMovementType::Opening, $stock, $admin, unitCost: $purchase);
            $created++;
        }

        foreach (self::CUSTOMERS as [$name, $phone, $limit]) {
            if (! Customer::query()->where('branch_id', $admin->branch_id)->where('phone', $phone)->exists()) {
                app(CustomerService::class)->create($admin, ['name' => $name, 'phone' => $phone, 'credit_limit' => $limit]);
            }
        }

        $this->command?->info("أُضيف {$created} منتجاً تجريبياً، والعملاء التجريبيون جاهزون.");
    }
}
