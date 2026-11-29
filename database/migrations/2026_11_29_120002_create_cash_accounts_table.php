<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * حسابات النقد: الصندوق النقدي، حساب بنكي، محفظة إلكترونية.
 * balance مخزّن مؤقتاً = Σin − Σout من cash_movements.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->string('name_ar', 80);
            $table->string('name_en', 80)->nullable();
            $table->enum('type', ['cash', 'bank', 'wallet']);
            $table->decimal('balance', 14, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->datetimes(3);

            $table->unique(['branch_id', 'name_ar']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_accounts');
    }
};
