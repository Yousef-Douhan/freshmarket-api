<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->string('name_ar', 80);
            $table->string('name_en', 80)->nullable();
            $table->enum('kind', ['vegetables', 'fruits', 'leafy', 'other'])->default('other');
            $table->string('color', 20)->nullable();
            $table->string('icon', 40)->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->datetimes(3);
            $table->softDeletesDatetime('deleted_at', 3);

            $table->unique(['branch_id', 'name_ar']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('categories');
    }
};
