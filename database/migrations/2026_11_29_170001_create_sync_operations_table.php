<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * سجل استلام عمليات المزامنة (القسم 6.10 و 10.3): العملية نفسها لا تُطبّق مرتين.
 * نفس operation_uuid بنفس payload_hash ← تُعاد النتيجة المحفوظة. بـ hash مختلف ← رفض.
 * العمليات المؤجلة (تعتمد على مستند لم يصل) لا تُحفظ هنا حتى تُطبَّق.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sync_operations', function (Blueprint $table) {
            $table->id();
            $table->uuid('operation_uuid')->unique();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('device_id')->constrained('devices')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('entity', 40);
            $table->string('action', 20);
            $table->uuid('entity_uuid')->nullable()->index();
            $table->char('payload_hash', 64);
            $table->unsignedBigInteger('client_seq');
            $table->dateTime('client_created_at', 3)->nullable();
            $table->dateTime('received_at', 3);
            $table->boolean('clock_skew')->default(false);
            $table->enum('status', ['applied', 'rejected', 'conflict']);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->unsignedBigInteger('result_id')->nullable(); // المعرّف النهائي على الخادم
            $table->json('result')->nullable();
            $table->string('error_code', 40)->nullable();
            $table->string('error_message', 500)->nullable();
            $table->datetimes(3);

            $table->index(['device_id', 'client_seq']);
            $table->index(['entity', 'entity_uuid', 'status']);
            $table->index(['branch_id', 'status', 'received_at']);
        });

        // فهارس السحب (keyset على updated_at, id)
        foreach (['customers', 'suppliers', 'stock_levels', 'categories'] as $name) {
            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->index(['updated_at', 'id'], "{$name}_sync_cursor");
            });
        }
    }

    public function down(): void
    {
        foreach (['customers', 'suppliers', 'stock_levels', 'categories'] as $name) {
            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->dropIndex("{$name}_sync_cursor");
            });
        }
        Schema::dropIfExists('sync_operations');
    }
};
