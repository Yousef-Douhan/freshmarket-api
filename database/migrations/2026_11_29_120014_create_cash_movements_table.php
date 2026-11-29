<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * دفتر الصندوق: كل شيكل دخل أو خرج من أي حساب نقد. لا يُعدَّل ولا يُحذف.
 * الديون غير المحصلة لا تظهر هنا أبداً.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_movements', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('cash_account_id')->constrained('cash_accounts')->restrictOnDelete();
            $table->foreignId('cash_shift_id')->nullable()->constrained('cash_shifts')->nullOnDelete();
            $table->enum('direction', ['in', 'out']);
            $table->decimal('amount', 14, 2);
            $table->enum('movement_type', [
                'opening', 'sale_payment', 'customer_payment', 'refund', 'supplier_payment',
                'expense', 'deposit', 'withdrawal', 'owner_draw', 'shift_difference', 'reversal',
            ]);
            $table->string('source_type', 30)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->dateTime('moved_at', 3);
            $table->string('notes', 255)->nullable();
            $table->foreignId('device_id')->nullable()->constrained('devices')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->dateTime('created_at', 3)->useCurrent();

            $table->index(['cash_account_id', 'moved_at']);
            $table->index(['cash_shift_id']);
            $table->index(['source_type', 'source_id']);
        });

        DB::statement('ALTER TABLE `cash_movements` ADD CONSTRAINT `chk_cash_movements_amount` CHECK (`amount` > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_movements');
    }
};
