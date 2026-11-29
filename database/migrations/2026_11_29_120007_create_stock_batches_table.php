<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * دفعات البضاعة للمنتجات التي تتبع تاريخ الانتهاء (track_batches).
 * purchase_item_id بلا FK الآن؛ يُضاف عند إنشاء جدول purchase_items.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_batches', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->unsignedBigInteger('purchase_item_id')->nullable()->index();
            $table->dateTime('received_at', 3);
            $table->date('expiry_date')->nullable();
            $table->decimal('initial_qty', 14, 3);
            $table->decimal('remaining_qty', 14, 3);
            $table->decimal('unit_cost', 14, 4);
            $table->enum('status', ['active', 'depleted', 'expired'])->default('active');
            $table->datetimes(3);

            $table->index(['product_id', 'status', 'expiry_date']);
        });

        DB::statement('ALTER TABLE `stock_batches` ADD CONSTRAINT `chk_stock_batches_qty` CHECK (`initial_qty` > 0 AND `remaining_qty` >= 0 AND `remaining_qty` <= `initial_qty`)');
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_batches');
    }
};
