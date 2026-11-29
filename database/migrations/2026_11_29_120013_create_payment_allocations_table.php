<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * توزيع الدفعة على الفواتير: عدة دفعات لنفس الفاتورة، أو دفعة واحدة لعدة فواتير.
 * purchase_id بلا FK الآن؛ يُضاف عند إنشاء جدول purchases.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained('payments')->restrictOnDelete();
            $table->foreignId('sale_id')->nullable()->constrained('sales')->restrictOnDelete();
            $table->unsignedBigInteger('purchase_id')->nullable()->index();
            $table->decimal('amount', 14, 2);
            $table->dateTime('created_at', 3)->useCurrent();

            $table->index('sale_id');
        });

        DB::statement('ALTER TABLE `payment_allocations` ADD CONSTRAINT `chk_pa_one_target` CHECK ((`sale_id` IS NULL) <> (`purchase_id` IS NULL))');
        DB::statement('ALTER TABLE `payment_allocations` ADD CONSTRAINT `chk_pa_amount` CHECK (`amount` > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_allocations');
    }
};
