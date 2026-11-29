<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * الموردون. يسبق products لأن products.default_supplier_id يشير إليه.
 * balance مخزّن مؤقتاً = Σcredit − Σdebit من party_ledger_entries (موجب = مستحق للمورد).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->string('name', 150)->index();
            $table->string('phone', 20)->nullable();
            $table->string('whatsapp', 20)->nullable();
            $table->string('contact_person', 120)->nullable();
            $table->string('address', 255)->nullable();
            $table->text('notes')->nullable();
            $table->decimal('balance', 14, 2)->default(0);
            $table->decimal('total_purchases', 14, 2)->default(0);
            $table->decimal('total_paid', 14, 2)->default(0);
            $table->dateTime('last_activity_at', 3)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->datetimes(3);
            $table->softDeletesDatetime('deleted_at', 3);

            $table->unique(['branch_id', 'phone']);
        });

        DB::statement('ALTER TABLE `suppliers` ADD CONSTRAINT `chk_suppliers_totals` CHECK (`total_purchases` >= 0 AND `total_paid` >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('suppliers');
    }
};
