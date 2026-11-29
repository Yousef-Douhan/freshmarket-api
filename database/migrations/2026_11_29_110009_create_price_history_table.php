<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * السجل التاريخي للأسعار: المصدر المعتمد للسعر.
 * السطر المفتوح (effective_to IS NULL) هو السعر الساري.
 * open_flag عمود محسوب = 1 للسطر المفتوح و NULL لغيره، والفهرس الفريد عليه
 * يمنع وجود سعرين ساريين لنفس (الوحدة، نوع السعر) لأن NULL لا يتكرر في الفهرس الفريد.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('price_history', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('product_unit_id')->constrained('product_units')->restrictOnDelete();
            $table->foreignId('batch_id')->nullable()->constrained('price_change_batches')->restrictOnDelete();
            $table->enum('price_type', ['sale', 'purchase']);
            $table->decimal('old_price', 14, 2)->nullable(); // NULL لأول سعر
            $table->decimal('new_price', 14, 2);
            $table->dateTime('effective_from', 3);
            $table->dateTime('effective_to', 3)->nullable();
            $table->unsignedTinyInteger('open_flag')->nullable()->storedAs('IF(`effective_to` IS NULL, 1, NULL)');
            $table->foreignId('changed_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('device_id')->nullable()->constrained('devices')->restrictOnDelete();
            $table->string('reason', 255)->nullable();
            $table->dateTime('created_at', 3)->useCurrent();

            $table->unique(['product_unit_id', 'price_type', 'open_flag'], 'price_history_one_open_unique');
            $table->index(['product_unit_id', 'price_type', 'effective_from'], 'price_history_lookup_index');
            $table->index('effective_from'); // تقرير تغيّر الأسعار حسب الفترة
        });

        DB::statement('ALTER TABLE `price_history` ADD CONSTRAINT `chk_price_history_new_price` CHECK (`new_price` >= 0)');
        DB::statement('ALTER TABLE `price_history` ADD CONSTRAINT `chk_price_history_period` CHECK (`effective_to` IS NULL OR `effective_to` >= `effective_from`)');
    }

    public function down(): void
    {
        Schema::dropIfExists('price_history');
    }
};
