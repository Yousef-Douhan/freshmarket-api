<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * التالف والهدر، والجرد، وإشعارات Laravel القياسية.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wastage_records', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('device_id')->nullable()->constrained('devices')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('batch_id')->nullable()->constrained('stock_batches')->restrictOnDelete();
            $table->foreignId('stock_movement_id')->constrained('stock_movements')->restrictOnDelete();
            $table->decimal('quantity', 14, 3); // بالوحدة الأساسية
            $table->enum('reason', ['spoiled', 'overripe', 'damaged', 'expired', 'returned_damaged', 'other']);
            $table->decimal('unit_cost', 14, 4);
            $table->decimal('total_cost', 14, 2);
            $table->string('notes', 255)->nullable();
            $table->string('photo_path', 255)->nullable();
            $table->foreignId('sale_return_id')->nullable()->constrained('sale_returns')->restrictOnDelete();
            $table->dateTime('recorded_at', 3);
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->datetimes(3);

            $table->index(['branch_id', 'recorded_at']);
            $table->index(['product_id', 'recorded_at']);
        });

        DB::statement('ALTER TABLE `wastage_records` ADD CONSTRAINT `chk_wastage_qty` CHECK (`quantity` > 0 AND `total_cost` >= 0)');

        Schema::create('stock_counts', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('device_id')->nullable()->constrained('devices')->restrictOnDelete();
            $table->string('count_no', 30);
            $table->enum('status', ['draft', 'approved', 'cancelled'])->default('draft');
            $table->enum('scope', ['full', 'category', 'selected']);
            $table->foreignId('category_id')->nullable()->constrained('categories')->restrictOnDelete();
            $table->dateTime('started_at', 3);
            $table->foreignId('started_by')->constrained('users')->restrictOnDelete();
            $table->dateTime('approved_at', 3)->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->decimal('difference_value', 14, 2)->default(0); // موجب = زيادة، سالب = عجز
            $table->string('notes', 255)->nullable();
            $table->datetimes(3);

            $table->unique(['branch_id', 'count_no']);
        });

        Schema::create('stock_count_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_count_id')->constrained('stock_counts')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->decimal('expected_qty', 14, 3);           // عند البدء، ثم يُحدَّث لحظة الاعتماد
            $table->decimal('counted_qty', 14, 3)->nullable(); // NULL = لم يُعدّ بعد
            $table->decimal('difference', 14, 3)->nullable();
            $table->decimal('unit_cost', 14, 4)->nullable();
            $table->decimal('difference_value', 14, 2)->nullable();
            $table->datetimes(3);

            $table->unique(['stock_count_id', 'product_id']);
        });

        DB::statement('ALTER TABLE `stock_count_items` ADD CONSTRAINT `chk_count_items` CHECK (`counted_qty` IS NULL OR `counted_qty` >= 0)');

        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('stock_count_items');
        Schema::dropIfExists('stock_counts');
        Schema::dropIfExists('wastage_records');
    }
};
