<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * أجهزة الجوال المسجلة: أساس المزامنة وترقيم الفواتير (كود الجهاز يدخل في رقم الفاتورة).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('devices', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->char('code', 3);                // مثل A01
            $table->string('name', 100);
            $table->string('platform', 20)->nullable();
            $table->string('app_version', 20)->nullable();
            $table->string('fcm_token', 255)->nullable();
            $table->dateTime('last_push_at', 3)->nullable();
            $table->dateTime('last_pull_at', 3)->nullable();
            $table->string('pull_cursor', 64)->nullable();
            $table->dateTime('revoked_at', 3)->nullable();
            $table->datetimes(3);

            $table->unique(['branch_id', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('devices');
    }
};
