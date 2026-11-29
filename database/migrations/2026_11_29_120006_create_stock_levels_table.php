<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * الرصيد الحالي لكل منتج: نسخة مخزّنة مؤقتاً تُحدَّث مع كل حركة،
 * ويمكن إعادة بنائها بالكامل من stock_movements في أي وقت.
 * الكمية بالوحدة الأساسية للمنتج، وقد تكون سالبة مؤقتاً (بيع قبل تسجيل الشراء).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_levels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->decimal('quantity', 14, 3)->default(0);
            $table->decimal('avg_cost', 14, 4)->default(0);
            $table->decimal('stock_value', 14, 2)->default(0);
            $table->unsignedBigInteger('last_movement_id')->nullable();
            $table->datetimes(3);

            $table->unique(['branch_id', 'product_id']);
            $table->index('updated_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_levels');
    }
};
