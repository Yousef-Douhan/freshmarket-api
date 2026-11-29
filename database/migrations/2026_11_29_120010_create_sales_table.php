<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * رأس فاتورة البيع. لا تُحذف ولا يتغير total بعد الإصدار.
 * الإلغاء = status voided + قيود عكسية. الأعمدة paid_amount و returned_amount
 * و balance_due و payment_status مخزّنة مؤقتاً وتُحسب من الدفعات والمرتجعات.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique(); // مفتاح منع التكرار في المزامنة
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('device_id')->constrained('devices')->restrictOnDelete();
            $table->string('invoice_no', 30);
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->string('customer_name_snapshot', 150)->nullable();
            $table->string('customer_phone_snapshot', 20)->nullable();
            $table->foreignId('cashier_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('cash_shift_id')->nullable()->constrained('cash_shifts')->nullOnDelete();
            $table->dateTime('sold_at', 3);
            $table->enum('status', ['completed', 'voided'])->default('completed');
            $table->enum('payment_status', ['paid', 'partial', 'unpaid']);

            $table->decimal('subtotal', 14, 2);
            $table->enum('discount_type', ['none', 'percent', 'amount'])->default('none');
            $table->decimal('discount_value', 10, 2)->default(0);
            $table->decimal('discount_amount', 14, 2)->default(0);
            $table->decimal('tax_amount', 14, 2)->default(0);
            $table->decimal('rounding_amount', 6, 2)->default(0);
            $table->decimal('total', 14, 2);
            $table->decimal('paid_amount', 14, 2)->default(0);
            $table->decimal('returned_amount', 14, 2)->default(0);
            $table->decimal('balance_due', 14, 2)->default(0);
            $table->decimal('cost_total', 14, 2)->default(0);

            $table->string('notes', 255)->nullable();
            $table->string('void_reason', 255)->nullable();
            $table->dateTime('voided_at', 3)->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->restrictOnDelete();

            // علامات المراجعة من المزامنة: سعر قديم، تجاوز سقف دين، مخزون سالب...
            $table->boolean('review_required')->default(false);
            $table->json('review_reasons')->nullable();
            $table->boolean('created_offline')->default(false);
            $table->dateTime('synced_at', 3)->nullable();
            $table->datetimes(3);

            $table->unique(['branch_id', 'invoice_no']);
            $table->index(['branch_id', 'sold_at']);
            $table->index(['customer_id', 'payment_status']);
            $table->index(['branch_id', 'status', 'payment_status']);
            $table->index('updated_at');
        });

        DB::statement('ALTER TABLE `sales` ADD CONSTRAINT `chk_sales_amounts` CHECK (`subtotal` >= 0 AND `discount_amount` >= 0 AND `total` >= 0 AND `paid_amount` >= 0 AND `returned_amount` >= 0 AND `cost_total` >= 0)');
        DB::statement('ALTER TABLE `sales` ADD CONSTRAINT `chk_sales_balance` CHECK (`balance_due` >= 0 AND `balance_due` = `total` - `paid_amount` - `returned_amount`)');
        DB::statement("ALTER TABLE `sales` ADD CONSTRAINT `chk_sales_void` CHECK ((`status` = 'voided') = (`voided_at` IS NOT NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('sales');
    }
};
