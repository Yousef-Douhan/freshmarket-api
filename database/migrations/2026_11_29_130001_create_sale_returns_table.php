<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * مرتجعات المبيعات: مستند مستقل مرتبط بالفاتورة الأصلية. الفاتورة الأصلية لا تُعدَّل بنودها.
 * applied_to_due = الجزء الذي خُصم من المتبقي على الفاتورة.
 * refunded_amount = الجزء الزائد الذي رُد نقداً (refund_method = cash) أو بقي رصيداً للعميل (account).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sale_returns', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('device_id')->nullable()->constrained('devices')->restrictOnDelete();
            $table->string('return_no', 30);
            $table->foreignId('sale_id')->constrained('sales')->restrictOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->dateTime('returned_at', 3);
            $table->enum('refund_method', ['cash', 'account']);
            $table->foreignId('cash_account_id')->nullable()->constrained('cash_accounts')->restrictOnDelete();
            $table->decimal('total', 14, 2);
            $table->decimal('applied_to_due', 14, 2)->default(0);
            $table->decimal('refunded_amount', 14, 2)->default(0);
            $table->decimal('cost_total', 14, 2)->default(0);
            $table->string('reason', 255);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->datetimes(3);

            $table->unique(['branch_id', 'return_no']);
            $table->index(['sale_id']);
            $table->index(['branch_id', 'returned_at']);
        });

        DB::statement('ALTER TABLE `sale_returns` ADD CONSTRAINT `chk_sale_returns_amounts` CHECK (`total` > 0 AND `applied_to_due` >= 0 AND `refunded_amount` >= 0 AND `applied_to_due` + `refunded_amount` = `total` AND `cost_total` >= 0)');

        Schema::create('sale_return_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_return_id')->constrained('sale_returns')->restrictOnDelete();
            $table->foreignId('sale_item_id')->constrained('sale_items')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->decimal('quantity', 14, 3);
            $table->decimal('base_quantity', 14, 3);
            $table->decimal('unit_price', 14, 4); // السعر الصافي بعد حصة خصم الفاتورة
            $table->decimal('line_total', 14, 2);
            $table->decimal('unit_cost', 14, 4);
            $table->decimal('line_cost', 14, 2);
            $table->enum('condition', ['resellable', 'damaged']);
            $table->datetimes(3);
        });

        DB::statement('ALTER TABLE `sale_return_items` ADD CONSTRAINT `chk_sale_return_items` CHECK (`quantity` > 0 AND `base_quantity` > 0 AND `line_total` >= 0 AND `line_cost` >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_return_items');
        Schema::dropIfExists('sale_returns');
    }
};
