<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * فواتير الشراء من الموردين وبنودها.
 * landed_unit_cost = تكلفة الوحدة الأساسية بعد توزيع خصم الفاتورة ومصاريف النقل،
 * وهي التكلفة التي يدخل بها المخزون.
 * يُضاف هنا أيضاً الـ FK المؤجل من stock_batches و payment_allocations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchases', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('device_id')->nullable()->constrained('devices')->restrictOnDelete();
            $table->string('purchase_no', 30);
            $table->string('supplier_invoice_no', 40)->nullable();
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->dateTime('purchased_at', 3);
            $table->enum('status', ['received', 'voided'])->default('received');
            $table->enum('payment_status', ['paid', 'partial', 'unpaid']);
            $table->decimal('subtotal', 14, 2);
            $table->decimal('discount_amount', 14, 2)->default(0);
            $table->decimal('extra_costs', 14, 2)->default(0);
            $table->decimal('total', 14, 2);
            $table->decimal('paid_amount', 14, 2)->default(0);
            $table->decimal('returned_amount', 14, 2)->default(0);
            $table->decimal('balance_due', 14, 2)->default(0);
            $table->string('attachment_path', 255)->nullable();
            $table->string('notes', 255)->nullable();
            $table->string('void_reason', 255)->nullable();
            $table->dateTime('voided_at', 3)->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->datetimes(3);

            $table->unique(['branch_id', 'purchase_no']);
            $table->index(['supplier_id', 'purchased_at']);
            $table->index(['branch_id', 'purchased_at']);
            $table->index(['supplier_id', 'payment_status']);
        });

        DB::statement('ALTER TABLE `purchases` ADD CONSTRAINT `chk_purchases_amounts` CHECK (`subtotal` >= 0 AND `discount_amount` >= 0 AND `extra_costs` >= 0 AND `total` >= 0 AND `paid_amount` >= 0 AND `returned_amount` >= 0)');
        DB::statement('ALTER TABLE `purchases` ADD CONSTRAINT `chk_purchases_balance` CHECK (`balance_due` >= 0 AND `balance_due` = `total` - `paid_amount` - `returned_amount`)');
        DB::statement("ALTER TABLE `purchases` ADD CONSTRAINT `chk_purchases_void` CHECK ((`status` = 'voided') = (`voided_at` IS NOT NULL))");

        Schema::create('purchase_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_id')->constrained('purchases')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('product_unit_id')->constrained('product_units')->restrictOnDelete();
            $table->string('unit_code', 10);
            $table->decimal('quantity', 14, 3);
            $table->decimal('conversion_factor', 14, 6);
            $table->decimal('base_quantity', 14, 3);
            $table->decimal('unit_cost', 14, 2);        // سعر وحدة الشراء كما في فاتورة المورد
            $table->decimal('discount_amount', 14, 2)->default(0);
            $table->decimal('line_total', 14, 2);
            $table->decimal('discount_share', 14, 2)->default(0);
            $table->decimal('extra_cost_share', 14, 2)->default(0);
            $table->decimal('landed_unit_cost', 14, 4); // للوحدة الأساسية بعد التوزيع
            $table->date('expiry_date')->nullable();
            $table->decimal('returned_quantity', 14, 3)->default(0);
            $table->datetimes(3);

            $table->index(['product_id', 'purchase_id']);
        });

        DB::statement('ALTER TABLE `purchase_items` ADD CONSTRAINT `chk_purchase_items` CHECK (`quantity` > 0 AND `base_quantity` > 0 AND `unit_cost` >= 0 AND `discount_amount` >= 0 AND `line_total` >= 0 AND `landed_unit_cost` >= 0 AND `returned_quantity` >= 0 AND `returned_quantity` <= `quantity`)');

        Schema::table('stock_batches', function (Blueprint $table) {
            $table->foreign('purchase_item_id')->references('id')->on('purchase_items')->restrictOnDelete();
        });

        Schema::table('payment_allocations', function (Blueprint $table) {
            $table->foreign('purchase_id')->references('id')->on('purchases')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payment_allocations', fn (Blueprint $t) => $t->dropForeign(['purchase_id']));
        Schema::table('stock_batches', fn (Blueprint $t) => $t->dropForeign(['purchase_item_id']));
        Schema::dropIfExists('purchase_items');
        Schema::dropIfExists('purchases');
    }
};
