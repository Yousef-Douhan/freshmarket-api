<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * بنود الفاتورة مع لقطة (Snapshot) للاسم والوحدة والسعر والتكلفة لحظة البيع.
 * تغيير سعر المنتج لاحقاً لا يمس هذه الصفوف أبداً.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sale_items', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('sale_id')->constrained('sales')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('product_unit_id')->constrained('product_units')->restrictOnDelete();

            // اللقطة
            $table->string('product_name_ar', 120);
            $table->string('product_name_en', 120)->nullable();
            $table->string('unit_code', 10);
            $table->decimal('conversion_factor', 14, 6);
            $table->decimal('list_price', 14, 2);
            $table->foreignId('price_history_id')->nullable()->constrained('price_history')->restrictOnDelete();

            $table->decimal('quantity', 14, 3);
            $table->decimal('base_quantity', 14, 3);
            $table->decimal('unit_price', 14, 2);
            $table->boolean('price_overridden')->default(false);
            $table->string('override_reason', 255)->nullable();
            $table->foreignId('override_approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->decimal('discount_amount', 14, 2)->default(0);
            $table->decimal('invoice_discount_share', 14, 2)->default(0);
            $table->decimal('line_total', 14, 2);
            $table->decimal('unit_cost', 14, 4);
            $table->decimal('line_cost', 14, 2);
            $table->decimal('returned_quantity', 14, 3)->default(0);
            $table->datetimes(3);

            $table->index(['product_id', 'sale_id']);
        });

        DB::statement('ALTER TABLE `sale_items` ADD CONSTRAINT `chk_sale_items_qty` CHECK (`quantity` > 0 AND `base_quantity` > 0 AND `returned_quantity` >= 0 AND `returned_quantity` <= `quantity`)');
        DB::statement('ALTER TABLE `sale_items` ADD CONSTRAINT `chk_sale_items_amounts` CHECK (`list_price` >= 0 AND `unit_price` >= 0 AND `discount_amount` >= 0 AND `invoice_discount_share` >= 0 AND `line_total` >= 0 AND `unit_cost` >= 0 AND `line_cost` >= 0)');
        DB::statement('ALTER TABLE `sale_items` ADD CONSTRAINT `chk_sale_items_override` CHECK (`price_overridden` = 0 OR `override_reason` IS NOT NULL)');
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_items');
    }
};
