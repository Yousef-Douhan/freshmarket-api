<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * العملاء. balance = Σdebit − Σcredit من party_ledger_entries (موجب = دين على العميل).
 * سجل واحد فقط لكل فرع هو «العميل النقدي» (is_walk_in) ولا يُسمح له بأي دين.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->string('name', 150)->index();
            $table->string('phone', 20)->nullable();
            $table->string('address', 255)->nullable();
            $table->text('notes')->nullable();
            $table->decimal('credit_limit', 14, 2)->nullable(); // NULL = بلا سقف
            $table->boolean('is_walk_in')->default(false);
            $table->unsignedTinyInteger('walk_in_flag')->nullable()->storedAs('IF(`is_walk_in` = 1, 1, NULL)');
            $table->decimal('balance', 14, 2)->default(0);
            $table->decimal('total_purchases', 14, 2)->default(0);
            $table->decimal('total_paid', 14, 2)->default(0);
            $table->dateTime('last_activity_at', 3)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->datetimes(3);
            $table->softDeletesDatetime('deleted_at', 3);

            $table->unique(['branch_id', 'phone']);
            $table->unique(['branch_id', 'walk_in_flag'], 'customers_one_walk_in_unique');
            $table->index('updated_at');
        });

        DB::statement('ALTER TABLE `customers` ADD CONSTRAINT `chk_customers_credit_limit` CHECK (`credit_limit` IS NULL OR `credit_limit` >= 0)');
        DB::statement('ALTER TABLE `customers` ADD CONSTRAINT `chk_customers_totals` CHECK (`total_purchases` >= 0 AND `total_paid` >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('customers');
    }
};
