<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * كل عملية حفظ أسعار (مفردة أو جماعية) = دفعة واحدة تجمع سطورها في price_history.
 * سجل غير قابل للتعديل: لا updated_at.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('price_change_batches', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('device_id')->nullable()->constrained('devices')->restrictOnDelete();
            $table->enum('method', ['single', 'bulk_percent', 'bulk_amount', 'bulk_manual', 'from_purchase']);
            $table->decimal('method_value', 10, 4)->nullable(); // مثل 10 = +10%
            $table->string('reason', 255)->nullable();
            $table->unsignedSmallInteger('items_count')->default(0);
            $table->dateTime('created_at', 3)->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('price_change_batches');
    }
};
