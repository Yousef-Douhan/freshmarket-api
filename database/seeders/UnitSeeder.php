<?php

namespace Database\Seeders;

use App\Enums\UnitMeasure;
use App\Models\Unit;
use Illuminate\Database\Seeder;

class UnitSeeder extends Seeder
{
    public function run(): void
    {
        $units = [
            ['code' => Unit::KG, 'name_ar' => 'كيلوغرام', 'name_en' => 'Kilogram', 'measure' => UnitMeasure::Weight, 'allows_fraction' => true],
            ['code' => Unit::G, 'name_ar' => 'غرام', 'name_en' => 'Gram', 'measure' => UnitMeasure::Weight, 'allows_fraction' => true],
            ['code' => Unit::PIECE, 'name_ar' => 'حبة', 'name_en' => 'Piece', 'measure' => UnitMeasure::Count, 'allows_fraction' => false],
            ['code' => Unit::BOX, 'name_ar' => 'صندوق', 'name_en' => 'Box', 'measure' => UnitMeasure::Count, 'allows_fraction' => false],
            ['code' => Unit::BUNDLE, 'name_ar' => 'ربطة', 'name_en' => 'Bundle', 'measure' => UnitMeasure::Count, 'allows_fraction' => false],
        ];

        foreach ($units as $unit) {
            Unit::updateOrCreate(['code' => $unit['code']], $unit);
        }
    }
}
