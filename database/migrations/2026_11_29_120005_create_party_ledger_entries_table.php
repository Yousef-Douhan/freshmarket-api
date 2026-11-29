<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * دفتر الذمم الموحد للعملاء والموردين: مصدر الحقيقة لكل الأرصدة وكشوف الحساب.
 * لا يُعدَّل ولا يُحذف: التصحيح بقيد عكسي فقط. لذلك لا updated_at.
 *
 * العميل:  debit يزيد ما عليه (فاتورة)، credit ينقصه (دفعة، مرتجع).
 * المورد:  credit يزيد ما له علينا (فاتورة شراء)، debit ينقصه (دفعة لهم).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('party_ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->restrictOnDelete();
            $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->restrictOnDelete();
            $table->dateTime('entry_date', 3);
            $table->enum('source_type', [
                'opening', 'sale', 'sale_void', 'sale_return', 'payment', 'payment_reversal',
                'purchase', 'purchase_void', 'purchase_return', 'adjustment',
            ]);
            $table->unsignedBigInteger('source_id')->nullable();
            $table->decimal('debit', 14, 2)->default(0);
            $table->decimal('credit', 14, 2)->default(0);
            $table->decimal('balance_after', 14, 2);
            $table->string('description', 255);
            $table->foreignId('device_id')->nullable()->constrained('devices')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->dateTime('created_at', 3)->useCurrent();

            $table->index(['customer_id', 'entry_date', 'id']);
            $table->index(['supplier_id', 'entry_date', 'id']);
            $table->index(['source_type', 'source_id']);
        });

        DB::statement('ALTER TABLE `party_ledger_entries` ADD CONSTRAINT `chk_ple_one_party` CHECK ((`customer_id` IS NULL) <> (`supplier_id` IS NULL))');
        DB::statement('ALTER TABLE `party_ledger_entries` ADD CONSTRAINT `chk_ple_amounts` CHECK (`debit` >= 0 AND `credit` >= 0 AND (`debit` = 0 OR `credit` = 0) AND (`debit` + `credit`) > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('party_ledger_entries');
    }
};
