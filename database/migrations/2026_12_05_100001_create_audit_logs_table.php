<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * سجل النشاط: من فعل ماذا، ومتى، ومن أي جهاز. يُكتب تلقائياً بعد كل عملية كتابة ناجحة
 * (RecordAuditLog) ولا يُعدَّل ولا يُحذف من الواجهة.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('device_id')->nullable()->constrained('devices')->nullOnDelete();
            $table->string('action', 60);          // اسم المسار: sales.void
            $table->string('category', 20);        // sales, stock, money, catalog, users, system
            $table->string('subject_type', 40)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('reference', 120)->nullable(); // رقم الفاتورة أو اسم المنتج للعرض
            $table->json('properties')->nullable();
            $table->string('ip', 45)->nullable();
            $table->dateTime('created_at', 3);

            $table->index(['branch_id', 'created_at']);
            $table->index(['branch_id', 'user_id', 'created_at']);
            $table->index(['subject_type', 'subject_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
    }
};
