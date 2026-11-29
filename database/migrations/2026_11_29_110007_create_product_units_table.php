<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * وحدات بيع كل منتج ومعاملاتها وأسعارها الحالية.
 * conversion_factor = عدد الوحدات الأساسية في هذه الوحدة: KG=1، G=0.001، BOX=10.
 * sale_price و purchase_price نسخة مخزّنة مؤقتاً من آخر سطر مفتوح في price_history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_units', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('unit_id')->constrained('units')->restrictOnDelete();
            $table->decimal('conversion_factor', 14, 6);
            $table->string('barcode', 40)->nullable()->unique();
            $table->decimal('sale_price', 14, 2)->default(0);
            $table->decimal('purchase_price', 14, 2)->default(0);
            $table->dateTime('price_updated_at', 3)->nullable();
            $table->boolean('is_default_sale')->default(false);
            $table->boolean('is_default_purchase')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->datetimes(3);

            $table->unique(['product_id', 'unit_id']);
            $table->index('updated_at');
        });

        DB::statement('ALTER TABLE `product_units` ADD CONSTRAINT `chk_product_units_factor` CHECK (`conversion_factor` > 0)');
        DB::statement('ALTER TABLE `product_units` ADD CONSTRAINT `chk_product_units_prices` CHECK (`sale_price` >= 0 AND `purchase_price` >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('product_units');
    }
};
