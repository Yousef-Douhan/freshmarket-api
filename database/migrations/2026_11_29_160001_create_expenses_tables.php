<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * المصروفات التشغيلية وأنواعها. المصروف لا يُحذف: الإلغاء = status voided + حركة صندوق عكسية.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expense_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->string('name_ar', 80);
            $table->string('name_en', 80)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->datetimes(3);

            $table->unique(['branch_id', 'name_ar']);
        });

        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('device_id')->nullable()->constrained('devices')->restrictOnDelete();
            $table->foreignId('expense_category_id')->constrained('expense_categories')->restrictOnDelete();
            $table->decimal('amount', 14, 2);
            $table->date('expense_date');
            $table->string('description', 255)->nullable();
            $table->foreignId('payment_method_id')->constrained('payment_methods')->restrictOnDelete();
            $table->foreignId('cash_account_id')->constrained('cash_accounts')->restrictOnDelete();
            $table->foreignId('cash_shift_id')->nullable()->constrained('cash_shifts')->nullOnDelete();
            $table->string('receipt_image_path', 255)->nullable();
            $table->enum('status', ['posted', 'voided'])->default('posted');
            $table->string('void_reason', 255)->nullable();
            $table->dateTime('voided_at', 3)->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->datetimes(3);

            $table->index(['branch_id', 'expense_date']);
            $table->index(['expense_category_id', 'expense_date']);
        });

        DB::statement('ALTER TABLE `expenses` ADD CONSTRAINT `chk_expenses_amount` CHECK (`amount` > 0)');
        DB::statement("ALTER TABLE `expenses` ADD CONSTRAINT `chk_expenses_void` CHECK ((`status` = 'voided') = (`voided_at` IS NOT NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('expenses');
        Schema::dropIfExists('expense_categories');
    }
};
