<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->string('name', 120);
            $table->string('username', 50)->unique();
            $table->string('phone', 20)->nullable()->unique();
            $table->string('email', 191)->nullable()->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            // PIN من 4-6 أرقام للدخول السريع وموافقات المدير على الجهاز
            $table->string('pin_hash')->nullable();
            $table->enum('locale', ['ar', 'en'])->default('ar');
            $table->boolean('is_active')->default(true);
            $table->dateTime('last_login_at', 3)->nullable();
            $table->rememberToken();
            $table->datetimes(3);
            // المستخدم يُعطَّل أو يُحذف حذفاً ناعماً فقط، لأن المستندات المالية تشير إليه
            $table->softDeletesDatetime('deleted_at', 3);
        });

        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('users');
    }
};
