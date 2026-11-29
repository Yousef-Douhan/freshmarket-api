<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ترقيم المستندات لكل جهاز ونوع وشهر: A01-2611-000123.
 * التطبيق يرقّم محلياً دون إنترنت، والخادم يحفظ آخر رقم أكّده لاستعادته عند إعادة التثبيت.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_sequences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('device_id')->constrained('devices')->restrictOnDelete();
            $table->enum('doc_type', ['sale', 'sale_return', 'purchase', 'purchase_return', 'payment', 'stock_count']);
            $table->char('period', 4); // YYMM
            $table->unsignedInteger('last_number')->default(0);
            $table->datetimes(3);

            $table->unique(['device_id', 'doc_type', 'period']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_sequences');
    }
};
