<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * دفتر المخزون: مصدر الحقيقة الوحيد للكميات والتكلفة. لا يُعدَّل ولا يُحذف.
 * quantity موجبة = دخول، سالبة = خروج، دائماً بالوحدة الأساسية للمنتج.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('batch_id')->nullable()->constrained('stock_batches')->restrictOnDelete();
            $table->enum('movement_type', [
                'opening', 'purchase', 'purchase_return', 'purchase_void',
                'sale', 'sale_return', 'sale_void',
                'wastage', 'count_adjustment', 'manual_adjustment',
            ]);
            $table->string('source_type', 30)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->decimal('quantity', 14, 3);
            $table->decimal('unit_cost', 14, 4);
            $table->decimal('total_cost', 14, 2);
            $table->decimal('qty_after', 14, 3);
            $table->decimal('avg_cost_after', 14, 4);
            $table->dateTime('moved_at', 3);
            $table->string('reason', 255)->nullable();
            $table->foreignId('device_id')->nullable()->constrained('devices')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->dateTime('created_at', 3)->useCurrent();

            $table->index(['product_id', 'moved_at', 'id']);
            $table->index(['source_type', 'source_id']);
            $table->index(['branch_id', 'movement_type', 'moved_at']);
        });

        DB::statement('ALTER TABLE `stock_movements` ADD CONSTRAINT `chk_stock_movements_qty` CHECK (`quantity` <> 0 AND `unit_cost` >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
    }
};
