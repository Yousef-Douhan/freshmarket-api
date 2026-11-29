<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('category_id')->constrained('categories')->restrictOnDelete();
            $table->string('name_ar', 120);
            $table->string('name_en', 120)->nullable();
            $table->string('sku', 40);
            $table->string('image_path', 255)->nullable();
            // الوحدة التي يُخزَّن بها المخزون (KG أو PC غالباً)
            $table->foreignId('base_unit_id')->constrained('units')->restrictOnDelete();
            $table->decimal('min_stock_qty', 14, 3)->default(0);
            $table->foreignId('default_supplier_id')->nullable()->constrained('suppliers')->nullOnDelete();
            // تتبع دفعات الشراء وتواريخ الانتهاء
            $table->boolean('track_batches')->default(false);
            $table->unsignedSmallInteger('shelf_life_days')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->datetimes(3);
            $table->softDeletesDatetime('deleted_at', 3);

            $table->unique(['branch_id', 'name_ar']);
            $table->unique(['branch_id', 'sku']);
            $table->index(['branch_id', 'is_active', 'category_id']);
            $table->index('updated_at'); // للسحب في المزامنة
            $table->fullText(['name_ar', 'name_en']);
        });

        DB::statement('ALTER TABLE `products` ADD CONSTRAINT `chk_products_min_stock` CHECK (`min_stock_qty` >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};
