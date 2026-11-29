<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * قاموس الوحدات: KG, G, PC, BOX, BUNDLE (تُملأ عبر Seeder).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('units', function (Blueprint $table) {
            $table->id();
            $table->string('code', 10)->unique();
            $table->string('name_ar', 30);
            $table->string('name_en', 30);
            $table->enum('measure', ['weight', 'count']);
            // KG = true، PC = false (لا يُباع نصف حبة)
            $table->boolean('allows_fraction')->default(false);
            $table->datetimes(3);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('units');
    }
};
