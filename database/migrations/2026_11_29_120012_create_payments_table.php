<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * كل مبلغ يدخل من عميل أو يخرج لمورد. uuid يمنع تسجيل الدفعة مرتين.
 * الدفعة لا تُعدَّل: الخطأ يُصحَّح بدفعة عكسية تشير للأصل (reversal_of_payment_id).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('device_id')->nullable()->constrained('devices')->restrictOnDelete();
            $table->string('receipt_no', 30);
            $table->enum('direction', ['in', 'out']);
            $table->foreignId('customer_id')->nullable()->constrained('customers')->restrictOnDelete();
            $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->restrictOnDelete();
            $table->foreignId('payment_method_id')->constrained('payment_methods')->restrictOnDelete();
            $table->foreignId('cash_account_id')->constrained('cash_accounts')->restrictOnDelete();
            $table->foreignId('cash_shift_id')->nullable()->constrained('cash_shifts')->nullOnDelete();
            $table->decimal('amount', 14, 2);
            $table->decimal('allocated_amount', 14, 2)->default(0);
            $table->dateTime('paid_at', 3);
            $table->string('reference', 80)->nullable();
            $table->enum('status', ['posted', 'reversed'])->default('posted');
            $table->foreignId('reversal_of_payment_id')->nullable()->constrained('payments')->restrictOnDelete();
            $table->foreignId('received_by')->constrained('users')->restrictOnDelete();
            $table->string('notes', 255)->nullable();
            $table->datetimes(3);

            $table->unique(['branch_id', 'receipt_no']);
            $table->index(['customer_id', 'paid_at']);
            $table->index(['supplier_id', 'paid_at']);
            $table->index(['branch_id', 'paid_at']);
        });

        DB::statement('ALTER TABLE `payments` ADD CONSTRAINT `chk_payments_one_party` CHECK ((`customer_id` IS NULL) <> (`supplier_id` IS NULL))');
        DB::statement('ALTER TABLE `payments` ADD CONSTRAINT `chk_payments_amounts` CHECK (`amount` > 0 AND `allocated_amount` >= 0 AND `allocated_amount` <= `amount`)');
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
