<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ورديات الصندوق: فتح برصيد افتتاحي، وإغلاق بعدّ فعلي وتسجيل الفرق.
 * open_flag + الفهرس الفريد = وردية مفتوحة واحدة فقط لكل جهاز.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_shifts', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('cash_account_id')->constrained('cash_accounts')->restrictOnDelete();
            $table->foreignId('device_id')->constrained('devices')->restrictOnDelete();
            $table->foreignId('opened_by')->constrained('users')->restrictOnDelete();
            $table->dateTime('opened_at', 3);
            $table->decimal('opening_amount', 14, 2);
            $table->foreignId('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('closed_at', 3)->nullable();
            $table->decimal('expected_amount', 14, 2)->nullable();
            $table->decimal('counted_amount', 14, 2)->nullable();
            $table->decimal('difference', 14, 2)->nullable();
            $table->string('notes', 255)->nullable();
            $table->enum('status', ['open', 'closed'])->default('open');
            $table->unsignedTinyInteger('open_flag')->nullable()->storedAs("IF(`status` = 'open', 1, NULL)");
            $table->datetimes(3);

            $table->unique(['device_id', 'open_flag'], 'cash_shifts_one_open_per_device');
            $table->index(['branch_id', 'opened_at']);
        });

        DB::statement('ALTER TABLE `cash_shifts` ADD CONSTRAINT `chk_cash_shifts_amounts` CHECK (`opening_amount` >= 0 AND (`counted_amount` IS NULL OR `counted_amount` >= 0))');
        DB::statement("ALTER TABLE `cash_shifts` ADD CONSTRAINT `chk_cash_shifts_closed` CHECK ((`status` = 'open') = (`closed_at` IS NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_shifts');
    }
};
