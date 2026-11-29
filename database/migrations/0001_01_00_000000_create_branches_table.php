<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * الفروع (المحل). فرع واحد حالياً، والعمود branch_id في الجداول الأخرى جاهز للتوسع.
 * هذا الملف يسبق users لأن users.branch_id يشير إليه.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->string('name_ar', 120);
            $table->string('name_en', 120)->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('address', 255)->nullable();
            $table->string('logo_path', 255)->nullable();
            $table->string('invoice_footer', 500)->nullable();
            $table->char('currency_code', 3)->default('ILS');
            $table->string('timezone', 40)->default('Asia/Hebron');
            $table->boolean('is_active')->default(true);
            $table->datetimes(3);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('branches');
    }
};
